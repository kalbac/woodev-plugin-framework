<?php
/**
 * A card that only waits for the marketplace leaves its row usable, with its own reset button (#2240).
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Products
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Products;

use Brain\Monkey\Functions;
use Woodev\Framework\Admin\Records\Action_Response;
use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Admin\Records\Records_Definition;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Activity;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Definition;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;
use Woodev\Framework\Marketplace\Price\Price_Refusal;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Releasing_Lifecycle;

require_once dirname( __DIR__ ) . '/Mappings/wp-term-stub.php';

/**
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Activity
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Definition
 */
final class WaitingRowResetTest extends Products_Test_Case {
	/**
	 * Whether the provider's activity reader is that of an adapter that opted in.
	 *
	 * @var bool
	 */
	private $open = false;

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

	public function test_a_send_waiting_for_its_next_try_leaves_its_row_usable_and_a_running_one_does_not(): void {
		$link_id = (int) $this->link_of( 10 )->link_id();
		$this->intents()->record( $this->account_id, $link_id, 22, Sync_State_Store::KIND_STOCK, [ 'stock' => 4 ] );
		$this->db->query( $this->db->prepare( 'UPDATE %i SET in_flight_rev = pending_rev, in_flight_payload = pending_payload WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), $link_id ) );

		$process = $this->send_process( 10, true );
		$this->assertSame( 'running', $process['state'], 'No deadline: it is being sent.' );
		$this->assertSame( 'Отправляется', $process['text'] );
		$this->assertArrayNotHasKey( 'keeps_row_open', $process );

		$later = gmdate( 'Y-m-d H:i:s', $this->now + 120 );
		$this->db->query( $this->db->prepare( 'UPDATE %i SET next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), $later, $link_id ) );

		$process = $this->send_process( 10, true );
		$this->assertSame( 'waiting', $process['state'] );
		$this->assertTrue( $process['keeps_row_open'] );
		$this->assertStringStartsWith( 'Ждёт отправки', $process['text'] );
		$this->assertLessThanOrEqual( Activity_Normalizer::MAX_TEXT_LENGTH, mb_strlen( $process['text'] ) );

		$unchanged = $this->send_process( 10, false );
		$this->assertSame( 'running', $unchanged['state'], 'An adapter that did not opt in is unchanged.' );
		$this->assertArrayNotHasKey( 'keeps_row_open', $unchanged );

		// The queues clear the deadline when a send starts; one still set, even a passed one, is a send that has not started.
		$this->db->query( $this->db->prepare( 'UPDATE %i SET next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), gmdate( 'Y-m-d H:i:s', $this->now - 5 ), $link_id ) );
		$this->assertSame( 'waiting', $this->send_process( 10, true )['state'], 'A deadline that passed but whose send has not started still waits.' );

		$this->db->query( $this->db->prepare( 'UPDATE %i SET next_attempt_at = NULL WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), $link_id ) );
		$this->assertSame( 'running', $this->send_process( 10, true )['state'], 'No deadline: it is being sent.' );
	}

	public function test_a_row_that_waits_only_to_resend_stock_offers_no_card_reset(): void {
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->open = true;
		$link_id    = (int) $this->link_of( 10 )->link_id();
		$this->intents()->record( $this->account_id, $link_id, 22, Sync_State_Store::KIND_STOCK, [ 'stock' => 4 ] );
		$this->db->query( $this->db->prepare( 'UPDATE %i SET in_flight_rev = pending_rev, in_flight_payload = pending_payload, next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), gmdate( 'Y-m-d H:i:s', $this->now + 120 ), $link_id ) );

		$row = $this->provider()->get_activity( $this->context(), [ $this->row_id( 10 ) ] )['rows'][0];

		$this->assertSame( 'waiting', $row['activity']['processes'][0]['state'] );
		$this->assertNotContains( Site_Products_Bulk::RESET_ROW, array_column( $row['actions'], 'id' ) );
	}

	public function test_a_price_that_waits_for_its_next_try_leaves_its_row_usable_without_a_card_reset(): void {
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->open = true;
		$link_id    = (int) $this->link_of( 10 )->link_id();
		$this->intents()->record( $this->account_id, $link_id, 0, Sync_State_Store::KIND_PRICE, [ 'price' => '120.00' ] );
		$this->db->query( $this->db->prepare( 'UPDATE %i SET in_flight_rev = pending_rev, in_flight_payload = pending_payload, next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), gmdate( 'Y-m-d H:i:s', $this->now + 120 ), $link_id ) );

		$row     = $this->provider()->get_activity( $this->context(), [ $this->row_id( 10 ) ] )['rows'][0];
		$process = $row['activity']['processes'][0];

		$this->assertSame( 'Отправка цены', $process['label'] );
		$this->assertSame( 'waiting', $process['state'] );
		$this->assertTrue( $process['keeps_row_open'] );
		$this->assertNotContains( Site_Products_Bulk::RESET_ROW, array_column( $row['actions'], 'id' ) );
	}

	public function test_a_held_or_refused_price_keeps_its_reason_whatever_its_deadline(): void {
		$link_id = (int) $this->link_of( 10 )->link_id();
		$this->intents()->record( $this->account_id, $link_id, 0, Sync_State_Store::KIND_PRICE, [ 'price' => '120.00' ] );
		$later = gmdate( 'Y-m-d H:i:s', $this->now + 120 );

		// A held pair may keep the snapshot of an expired upload; a refused one has none.
		foreach ( [ Sync_Reason::PRICE_GROUP_DIFFERS => true, Price_Refusal::REFUSED => false ] as $code => $snapshot ) {
			$this->db->query( $this->db->prepare( 'UPDATE %i SET in_flight_rev = ' . ( $snapshot ? 'pending_rev' : 'NULL' ) . ', in_flight_payload = ' . ( $snapshot ? 'pending_payload' : 'NULL' ) . ', error_code = %s, last_error = %s, next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), $code, 'held', $later, $link_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed fragments.

			$process = $this->send_process( 10, true );

			$this->assertSame( 'failed', $process['state'], $code );
			$this->assertArrayNotHasKey( 'keeps_row_open', $process );
			$this->assertStringNotContainsString( 'повторим', $process['text'] );
		}

		$this->db->query( $this->db->prepare( 'UPDATE %i SET error_code = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), Price_Refusal::EXPIRED, $link_id ) );
		$this->assertSame( 'waiting', $this->send_process( 10, true )['state'], 'An expired upload may wait for its next try.' );
	}

	public function test_a_send_tried_as_often_as_allowed_is_failed_not_waiting(): void {
		$link_id = (int) $this->link_of( 10 )->link_id();
		$later   = gmdate( 'Y-m-d H:i:s', $this->now + 1800 );

		$this->intents()->record( $this->account_id, $link_id, 22, Sync_State_Store::KIND_STOCK, [ 'stock' => 4 ] );
		$this->db->query( $this->db->prepare( 'UPDATE %i SET in_flight_rev = pending_rev, in_flight_payload = pending_payload, attempts = 3, last_error = %s, next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), 'HTTP 500', $later, $link_id ) );

		$this->assertSame( 'waiting', $this->send_process( 10, true, [ 'stock' => 5 ] )['state'], 'Attempts are left.' );
		$this->assertSame( 'failed', $this->send_process( 10, true, [ 'stock' => 3 ] )['state'] );
		$this->assertSame( 'running', $this->send_process( 10, false, [ 'stock' => 3 ] )['state'], 'An adapter that did not opt in is unchanged.' );

		$this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), $link_id ) );
		$this->intents()->record( $this->account_id, $link_id, 0, Sync_State_Store::KIND_PRICE, [ 'price' => '120.00' ] );
		$this->db->query( $this->db->prepare( 'UPDATE %i SET in_flight_rev = pending_rev, in_flight_payload = pending_payload, attempts = 3, last_error = %s, next_attempt_at = %s WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), 'HTTP 500', $later, $link_id ) );

		$this->assertSame( 'failed', $this->send_process( 10, true, [ 'price' => 3 ] )['state'] );

		$this->db->query( $this->db->prepare( 'UPDATE %i SET pending_rev = pending_rev + 1 WHERE link_id = %d', Sqlite_Tables::table( 'sync_state' ), $link_id ) );
		$this->assertSame( 'waiting', $this->send_process( 10, true, [ 'price' => 3 ] )['state'], 'A newer price starts its own count.' );
	}

	/**
	 * @param int  $product_id Product.
	 * @param bool $open       Whether the adapter opted in.
	 * @param array<string,int> $caps  Attempt caps.
	 * @return array<string,mixed> The first process of the product's row.
	 */
	private function send_process( int $product_id, bool $open, array $caps = [] ): array {
		$activity = new Site_Products_Activity( $this->ledger(), $this->db, Sqlite_Tables::table( 'sync_state' ), Sqlite_Tables::table( 'accounts' ), $this->clock(), null, null, $open, $caps );
		$link     = $this->link_of( $product_id );

		return $activity->for_offers( $this->account_id, [ $product_id => [ 'link_id' => $link->link_id(), 'card_state' => $link->card_state() ] ] )[ $product_id ]['processes'][0];
	}

	public function test_the_row_button_is_declared_only_on_request(): void {
		$plain   = Records_Definition::from_array( $this->provider()->get_definition( $this->context() ) );
		$waiting = Records_Definition::from_array( Site_Products_Definition::build( [], 'Тестмаркет', [], [], '', true ) );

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

	public function test_the_applied_reset_answers_with_the_row_as_it_is_now(): void {
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$this->open                 = true;
		$this->lifecycle            = new Scripted_Releasing_Lifecycle();
		$this->gateway->task_number = '';

		$product = $this->add_product( [ 'sku' => 'NB-1' ] );
		$product->shouldReceive( 'get_image_id' )->andReturn( 0 );

		$id = (int) $product->get_id();
		$this->shop->product( $id, 'Новинка', 'NB-1', null, null, 'simple' );
		$this->service()->enqueue( $this->account_now(), [ $id ] );
		$this->export_runner()->run( $this->account_id, [ (int) $this->link_of( $id )->link_id() ], 0 );

		$waiting = $this->provider()->get_activity( $this->context(), [ $this->row_id( $id ) ] )['rows'][0];
		$this->assertContains( Site_Products_Bulk::RESET_ROW, array_column( $waiting['actions'], 'id' ) );

		$result = $this->provider()->apply( $this->context(), Site_Products_Bulk::RESET_ROW, [ $this->row_id( $id ) ], [] );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( [ $this->row_id( $id ) ], array_column( $result['rows'], 'id' ) );
		$this->assertNotContains( Site_Products_Bulk::RESET_ROW, array_column( $result['rows'][0]['actions'], 'id' ) );
		$this->assertSame( [], $result['rows'][0]['activity']['processes'] );

		$definition = Records_Definition::from_array( Site_Products_Definition::build( [], 'Тестмаркет', [], [], '', true ) );
		$body       = Action_Response::apply( $definition, $definition->get_action( Site_Products_Bulk::RESET_ROW ), $result );
		$this->assertIsArray( $body, 'The engine accepts the answer.' );
		$this->assertCount( 1, $body['rows'] );
	}

	public function test_a_reset_variation_answers_with_its_own_row_and_its_parents(): void {
		Functions\when( 'get_edit_post_link' )->justReturn( '' );

		$result = $this->provider()->apply( $this->context(), Site_Products_Bulk::RESET_ROW, [ $this->row_id( 21 ) ], [] );

		$this->assertSame( 1, $result['accepted'] );
		$this->assertSame( [ $this->row_id( 20 ), $this->row_id( 21 ) ], array_column( $result['rows'], 'id' ) );

		$again = $this->provider()->apply( $this->context(), Site_Products_Bulk::RESET_ROW, [ $this->row_id( 21 ) ], [] );

		$this->assertSame( 0, $again['accepted'] );
		$this->assertArrayNotHasKey( 'rows', $again, 'Nothing was reset, nothing to redraw.' );
	}

	protected function activity(): Site_Products_Activity {
		return new Site_Products_Activity( $this->ledger(), $this->db, Sqlite_Tables::table( 'sync_state' ), Sqlite_Tables::table( 'accounts' ), $this->clock(), null, null, $this->open );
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
