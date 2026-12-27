<?php
/**
 * Unit tests for the admin-ajax side of cancelling a posting.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Order;

use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Guard\Admin_Guard;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Ajax;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Refused;
use Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Cancel;
use Woodev\Framework\Marketplace\Admin\Product\Screen_Names;
use Woodev\Framework\Marketplace\Admin\Shared\Label_Availability;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Action_Gate;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Allowed_Actions;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Fake_Order_Canceller;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Fake_Cancel_Storage;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Fake_Reasonless_Canceller;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Json_Answer;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Account_Store;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Order_Meta;
use Woodev\Tests\Unit\TestCase;

/**
 * The order is read through `wc_get_order()` only, so the same code serves the posts table and HPOS; the nonce is the order's own,
 * and a user without `edit_shop_orders` or an order that is not this marketplace's never reaches the marketplace.
 */
final class CancelAjaxTest extends TestCase {
	use Fake_Cancel_Storage;

	private const ORDER_ID = 5501;

	/**
	 * Accounts.
	 *
	 * @var Fake_Account_Store
	 */
	private $accounts;

	/**
	 * Order meta.
	 *
	 * @var Fake_Order_Meta
	 */
	private $meta;

	/**
	 * The scripted marketplace.
	 *
	 * @var Fake_Order_Canceller
	 */
	private $canceller;

	/**
	 * Orders by id.
	 *
	 * @var array<int,\WC_Order>
	 */
	private $orders = [];

	/**
	 * Notes added to the order.
	 *
	 * @var string[]
	 */
	private $notes = [];

	/**
	 * Whether the licence is in force.
	 *
	 * @var bool
	 */
	private $licensed = true;

	/**
	 * Lines logged.
	 *
	 * @var string[]
	 */
	private $logged = [];

	/**
	 * The rule the handler is built with; none by default.
	 *
	 * @var Posting_Action_Gate|null
	 */
	private $gate;

	/**
	 * Boots the doubles: a licensed user, a valid nonce, one enabled account, one marketplace order.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->licensed = true;
		$this->logged   = [];
		$this->gate     = null;

		Json_Answer::install();
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin.php?page=x' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return 'nonce-for-' . self::ORDER_ID === $nonce && 'woodev_fake_cancel_' . self::ORDER_ID === $action ? 1 : false;
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wc_get_order' )->alias(
			function ( $id ) {
				return $this->orders[ (int) $id ] ?? false;
			}
		);

		$this->accounts  = new Fake_Account_Store();
		$this->meta      = new Fake_Order_Meta();
		$this->canceller = new Fake_Order_Canceller();
		$this->add_account( true, [] );
		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-100', false );

		$_POST = [
			'order_id' => (string) self::ORDER_ID,
			'nonce'    => 'nonce-for-' . self::ORDER_ID,
		];
	}

	/**
	 * Clears the request.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->restore_cancel_db();
		$_POST = [];
		parent::tearDown();
	}

	public function test_reasons_are_listed_for_an_owned_open_order(): void {
		$answer = $this->call( 'handle_reasons' );

		$this->assertTrue( $answer->success );
		$this->assertSame( $this->canceller->reasons, $answer->data['reasons'] );
		$this->assertSame( 9, $answer->data['other_reason'] );
	}

	public function test_cancel_calls_the_marketplace_adds_a_note_and_queues_the_refresh(): void {
		$_POST['reason_id'] = '9';
		$_POST['message']   = 'Склад закрыт';

		$answer = $this->call( 'handle_cancel' );

		$this->assertTrue( $answer->success );
		$this->assertSame( [ [ 1, 'P-100', 9, 'Склад закрыт' ] ], $this->canceller->cancelled );
		$this->assertSame( [ [ 1, 'P-100' ] ], $this->canceller->refreshed );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'P-100', $this->notes[0] );
		$this->assertStringContainsString( 'Другое', $this->notes[0] );
	}

	public function test_a_wrong_nonce_is_refused_before_anything_else(): void {
		$_POST['nonce'] = 'forged';

		foreach ( [ 'handle_reasons', 'handle_cancel' ] as $handler ) {
			$answer = $this->call( $handler );

			$this->assertFalse( $answer->success, $handler );
			$this->assertSame( 403, $answer->status, $handler );
		}

		$this->assertSame( 0, $this->canceller->reason_calls );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_the_nonce_of_another_order_does_not_authorise_this_one(): void {
		$this->add_order( 5502, 'cabinet-1', 'P-200', false );
		$_POST['order_id'] = '5502'; // The nonce in the request belongs to order 5501.

		$answer = $this->call( 'handle_cancel' );

		$this->assertSame( 403, $answer->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_a_missing_nonce_or_order_id_is_refused(): void {
		unset( $_POST['nonce'] );
		$this->assertSame( 403, $this->call( 'handle_cancel' )->status );

		$_POST['nonce']    = 'nonce-for-' . self::ORDER_ID;
		$_POST['order_id'] = [ '5501' ];
		$this->assertSame( 403, $this->call( 'handle_cancel' )->status );
	}

	public function test_a_user_without_the_capability_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$answer = $this->call( 'handle_cancel' );

		$this->assertSame( 403, $answer->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_an_order_of_nobody_s_account_is_a_404_and_the_marketplace_is_not_asked(): void {
		$this->add_order( self::ORDER_ID, 'cabinet-other', 'P-100', false );

		$answer = $this->call( 'handle_cancel' );

		$this->assertSame( 404, $answer->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_an_order_without_a_posting_is_a_404(): void {
		$this->add_order( self::ORDER_ID, 'cabinet-1', '', false );

		$this->assertSame( 404, $this->call( 'handle_reasons' )->status );
		$this->assertSame( 0, $this->canceller->reason_calls );
	}

	public function test_an_unknown_order_is_a_404(): void {
		$this->orders = [];

		$this->assertSame( 404, $this->call( 'handle_reasons' )->status );
	}

	public function test_a_disabled_account_is_a_409(): void {
		$this->accounts = new Fake_Account_Store();
		$this->add_account( false, [] );

		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_an_account_that_does_not_receive_orders_is_a_409(): void {
		$this->accounts = new Fake_Account_Store();
		$this->add_account( true, [ 'orders_enabled' => false ] );

		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_a_finished_posting_cannot_be_cancelled(): void {
		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-100', true );
		$_POST['reason_id'] = '1';

		$answer = $this->call( 'handle_cancel' );

		$this->assertSame( 409, $answer->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_an_account_whose_key_cannot_write_is_refused_before_the_marketplace_is_asked(): void {
		$this->gate         = new Posting_Action_Gate( new Label_Availability( null ), null, '__return_false' );
		$_POST['reason_id'] = '1';

		$reasons = $this->call( 'handle_reasons' );
		$cancel  = $this->call( 'handle_cancel' );

		$this->assertSame( [ 409, 409 ], [ $reasons->status, $cancel->status ] );
		$this->assertStringContainsString( 'не позволяет менять данные на маркетплейсе', $cancel->data['message'] );
		$this->assertSame( [], $this->canceller->cancelled );
		$this->assertSame( 0, $this->canceller->reason_calls );
	}

	public function test_a_posting_the_marketplace_does_not_allow_to_cancel_is_refused_with_its_sentence(): void {
		$this->gate         = new Posting_Action_Gate( new Label_Availability( null ), $this->allowed( [ 'label' ] ) );
		$_POST['reason_id'] = '1';

		$answer = $this->call( 'handle_cancel' );

		$this->assertSame( 409, $answer->status );
		$this->assertSame( 'Маркетплейс сейчас не разрешает отменить это отправление — например, оно уже передано в доставку.', $answer->data['message'] );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_a_posting_the_marketplace_allows_to_cancel_is_cancelled_as_before(): void {
		$this->gate         = new Posting_Action_Gate( new Label_Availability( null ), $this->allowed( [ 'cancel' ] ), '__return_true' );
		$_POST['reason_id'] = '1';

		$this->assertTrue( $this->call( 'handle_cancel' )->success );
		$this->assertCount( 1, $this->canceller->cancelled );
	}

	public function test_a_refusal_of_the_marketplace_is_passed_on_with_its_status(): void {
		$_POST['reason_id'] = '77'; // The fake refuses an unknown reason with 422.

		$answer = $this->call( 'handle_cancel' );

		$this->assertFalse( $answer->success );
		$this->assertSame( 422, $answer->status );
		$this->assertSame( [], $this->notes );
	}

	public function test_without_a_licence_neither_the_reasons_nor_the_cancellation_reach_the_marketplace(): void {
		$this->licensed     = false;
		$_POST['reason_id'] = '1';

		foreach ( [ 'handle_reasons', 'handle_cancel' ] as $handler ) {
			$answer = $this->call( $handler );

			$this->assertFalse( $answer->success, $handler );
			$this->assertSame( 403, $answer->status, $handler );
		}

		$this->assertSame( 0, $this->canceller->reason_calls );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_a_failure_that_is_not_a_refusal_is_a_502_and_is_logged(): void {
		$this->canceller = new class() extends Fake_Order_Canceller {
			public function reasons( \Woodev\Framework\Marketplace\Account\Account $account, string $posting_number ): array {
				throw new \RuntimeException( 'HTTP 503' );
			}
		};

		$answer = $this->call( 'handle_reasons' );

		$this->assertFalse( $answer->success );
		$this->assertSame( 502, $answer->status );
		$this->assertCount( 1, $this->logged );
		$this->assertStringContainsString( 'HTTP 503', $this->logged[0] );
	}

	public function test_an_empty_reason_list_is_a_422(): void {
		$this->canceller->reasons = [];

		$this->assertSame( 422, $this->call( 'handle_reasons' )->status );
	}

	/**
	 * Ozon Seller 2.0.0 refuses with a 502; the sentence must not travel in a 5xx, which a proxy may replace (#2063).
	 */
	public function test_an_adapter_s_502_refusal_goes_out_as_a_422_with_its_sentence(): void {
		$this->canceller = new class() extends Fake_Order_Canceller {
			public function reasons( \Woodev\Framework\Marketplace\Account\Account $account, string $posting_number ): array {
				throw new Cancel_Refused( 'Ozon: отправление уже в доставке.', 502 );
			}

			public function cancel( \Woodev\Framework\Marketplace\Account\Account $account, string $posting_number, int $reason_id, string $message ): array {
				$this->cancelled[] = [ $account->id(), $posting_number, $reason_id, $message ];
				throw new Cancel_Refused( 'Ozon: отправление уже в доставке.', 502 );
			}
		};
		$_POST['reason_id'] = '1';

		foreach ( [ 'handle_reasons', 'handle_cancel' ] as $handler ) {
			$answer = $this->call( $handler );

			$this->assertSame( 422, $answer->status, $handler );
			$this->assertSame( 'Ozon: отправление уже в доставке.', $answer->data['message'], $handler );
		}

		$this->assertSame( [], $this->logged );
		$this->assertSame( 422, $this->call( 'handle_cancel' )->status );
		$this->assertCount( 2, $this->canceller->cancelled, 'Ozon can retry its legacy 502 refusal.' );
	}

	public function test_a_cancellation_that_takes_no_reason_ignores_the_request_s_reason_and_writes_a_note_without_one(): void {
		$this->fake_cancel_lock();
		$this->canceller    = new Fake_Reasonless_Canceller();
		$_POST['reason_id'] = '9';
		$_POST['message']   = 'Склад закрыт';

		$reasons = $this->call( 'handle_reasons' );
		$cancel  = $this->call( 'handle_cancel' );

		$this->assertSame( [], $reasons->data['reasons'] );
		$this->assertTrue( $cancel->success );
		$this->assertSame( 0, $this->canceller->reason_calls );
		$this->assertSame( [ [ 1, 'P-100', 0, '' ] ], $this->canceller->cancelled );
		$this->assertSame( [ 'Отправление P-100 отменено: Fake, из WooCommerce.' ], $this->notes );
	}

	public function test_an_accepted_reasonless_cancel_blocks_both_screens_until_the_refresh_observes_terminal_state(): void {
		$this->fake_cancel_lock();
		$this->canceller = new Fake_Reasonless_Canceller();

		$this->assertTrue( $this->call( 'handle_cancel' )->success );
		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-100', false );

		$pending = $this->call( 'handle_cancel' );
		$this->assertSame( 409, $pending->status );
		$this->assertSame( 'Результат отмены ещё не подтверждён. Дождитесь обновления заказа.', $pending->data['message'] );

		$table = new Site_Orders_Cancel( $this->canceller, new License_Gate( '__return_true' ), 'Fake' );
		try {
			$table->cancel( $this->accounts->get( 1 ), $this->orders[ self::ORDER_ID ], 0, '' );
			$this->fail( 'The table must see the order screen’s cancellation.' );
		} catch ( Cancel_Refused $e ) {
			$this->assertSame( $pending->data['message'], $e->getMessage() );
		}

		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-100', true );
		$finished = $this->call( 'handle_cancel' );
		$this->assertSame( 409, $finished->status );
		$this->assertStringContainsString( 'уже завершено или отменено', $finished->data['message'] );
		$this->assertSame( [ [ 1, 'P-100', 0, '' ] ], $this->canceller->cancelled );
		$this->assertSame( [ [ 1, 'P-100' ] ], $this->canceller->refreshed );
		$this->assertCount( 1, $this->notes );
	}

	public function test_the_order_screen_holds_an_unclassified_transport_failure(): void {
		$this->fake_cancel_lock();
		$canceller          = new Fake_Reasonless_Canceller();
		$canceller->failure = new \RuntimeException( 'Connection ended before a response.' );
		$this->canceller    = $canceller;

		$this->assertSame( 502, $this->call( 'handle_cancel' )->status );
		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [ [ 1, 'P-100', 0, '' ] ], $canceller->cancelled );
		$this->assertSame( [ [ 1, 'P-100' ] ], $canceller->refreshed );
		$this->assertSame( [], $this->notes );
	}

	public function test_a_busy_order_lock_or_failed_receipt_write_sends_nothing(): void {
		$this->fake_cancel_lock();
		$this->canceller = new Fake_Reasonless_Canceller();

		$this->cancel_lock_busy = true;
		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [], $this->canceller->cancelled );

		$this->cancel_lock_busy     = false;
		$this->cancel_reads_fail    = true;
		$this->assertSame( 502, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [], $this->canceller->cancelled );

		$this->cancel_reads_fail    = false;
		$this->cancel_meta_writable = false;
		$this->assertSame( 502, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [], $this->canceller->cancelled );

		$this->cancel_meta_writable = true;
		$this->assertTrue( $this->call( 'handle_cancel' )->success );
		$this->assertCount( 1, $this->canceller->cancelled );
	}

	public function test_timeout_and_ambiguous_refusal_hold_even_when_refresh_throws(): void {
		$this->fake_cancel_lock();
		$canceller             = new Fake_Reasonless_Canceller();
		$canceller->on_refresh = static function (): void {
			throw new \RuntimeException( 'fixture refresh failed' );
		};
		$this->canceller = $canceller;

		foreach ( [ 408 => 408, 502 => 422 ] as $status => $http_status ) {
			$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-' . $status, false );
			$canceller->failure = new Cancel_Refused( 'Uncertain fixture ' . $status, $status );
			$answer             = $this->call( 'handle_cancel' );
			$this->assertSame( $http_status, $answer->status );
			$this->assertSame( 'Uncertain fixture ' . $status, $answer->data['message'] );
			$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		}

		$this->assertCount( 2, $canceller->cancelled );
		$this->assertCount( 2, $canceller->refreshed );
		$this->assertSame( [], $this->notes );
	}

	public function test_release_failure_keeps_the_success_and_runs_the_existing_refresh(): void {
		$this->fake_cancel_lock();
		$this->cancel_release_throws = true;
		$this->canceller             = new Fake_Reasonless_Canceller();
		Functions\expect( 'error_log' )->once()->with( '[woodev] Could not release the cancellation lock for order ' . self::ORDER_ID );

		$this->assertTrue( $this->call( 'handle_cancel' )->success );
		$this->assertSame( [ [ 1, 'P-100' ] ], $this->canceller->refreshed );
		$this->assertCount( 1, $this->notes );
	}

	public function test_a_failed_cleanup_and_lock_release_preserve_the_refusal_and_retry(): void {
		$this->fake_cancel_lock();
		$this->cancel_delete_throws  = true;
		$this->cancel_release_throws = true;
		$canceller                  = new Fake_Reasonless_Canceller();
		$canceller->failure         = new Cancel_Refused( 'Confirmed fixture refusal', 422 );
		$this->canceller            = $canceller;
		Functions\expect( 'error_log' )->once()->with( '[woodev] Could not release the cancellation lock for order ' . self::ORDER_ID );

		$answer = $this->call( 'handle_cancel' );
		$this->assertSame( 422, $answer->status );
		$this->assertSame( 'Confirmed fixture refusal', $answer->data['message'] );
		$this->assertSame( [], $canceller->refreshed );

		$this->cancel_locks          = [];
		++$this->cancel_connection;
		$this->cancel_release_throws = false;
		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-100', false );
		$this->assertTrue( $this->call( 'handle_cancel' )->success );
		$this->assertCount( 2, $canceller->cancelled );
	}

	public function test_when_cleanup_cannot_write_proof_the_refusal_is_preserved_and_retry_stays_held(): void {
		$this->fake_cancel_lock();
		$canceller            = new Fake_Reasonless_Canceller();
		$canceller->failure   = new Cancel_Refused( 'Confirmed fixture refusal', 422 );
		$canceller->on_cancel = function (): void {
			$this->cancel_meta_writable = false;
		};
		$this->canceller = $canceller;
		Functions\expect( 'error_log' )->once()->with( \Mockery::pattern( '/Could not clear proven unsent or refused cancellation receipt/' ) );

		$answer = $this->call( 'handle_cancel' );
		$this->assertSame( 422, $answer->status );
		$this->assertSame( 'Confirmed fixture refusal', $answer->data['message'] );
		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertCount( 1, $canceller->cancelled );
		$this->assertSame( [ [ 1, 'P-100' ] ], $canceller->refreshed );
	}

	public function test_loss_before_sending_clears_only_the_attempt_that_lost_the_lock(): void {
		$this->fake_cancel_lock();
		$this->canceller          = new Fake_Reasonless_Canceller();
		$this->after_cancel_write = function ( int $id, string $key ): void {
			$this->after_cancel_write = null;
			++$this->cancel_connection;
			$this->cancel_locks[ \Woodev\Framework\Shipping\Order\Order_Lock::name( 'mp_cancel', $id ) ] = $this->cancel_connection;
			$this->saved_cancel_meta[ $id ][ $key ][] = 'concurrent-attempt';
		};

		$this->assertSame( 502, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [ [ 'concurrent-attempt' ] ], array_values( $this->saved_cancel_meta[ self::ORDER_ID ] ) );
		$this->assertTrue( \Woodev\Framework\Shipping\Order\Order_Lock::is_held( 'mp_cancel', self::ORDER_ID ) );
		$this->cancel_locks = [];
		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertSame( [], $this->canceller->cancelled );
	}

	public function test_receipt_is_scoped_to_the_adapter_account_and_posting_on_one_order(): void {
		$this->fake_cancel_lock();
		$canceller          = new Fake_Reasonless_Canceller();
		$this->canceller    = $canceller;
		$canceller->failure = new Cancel_Refused( 'Ambiguous fixture refusal', 502 );
		$this->assertSame( 422, $this->call( 'handle_cancel' )->status );

		$table = new Site_Orders_Cancel( $canceller, new License_Gate( '__return_true' ), 'Fake' );
		$order = $this->orders[ self::ORDER_ID ];
		$table->cancel( new Account( 2, 'fake', 'Another account', true, [], null, [] ), $order, 0, '' );
		$table->cancel( new Account( 1, 'other-adapter', 'Another marketplace', true, [], null, [] ), $order, 0, '' );
		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-200', false );
		$this->assertTrue( $this->call( 'handle_cancel' )->success );

		$this->add_order( self::ORDER_ID, 'cabinet-1', 'P-100', false );
		$this->assertSame( 409, $this->call( 'handle_cancel' )->status );
		$this->assertCount( 4, $canceller->cancelled );
	}

	/**
	 * Runs a handler and returns the answer it sent.
	 *
	 * @param string $handler `handle_reasons` or `handle_cancel`.
	 * @return Json_Answer
	 */
	private function call( string $handler ): Json_Answer {
		$ajax = new Cancel_Ajax( new Admin_Guard(), $this->accounts, $this->meta, $this->canceller,
			new Screen_Names( 'fake', 'Fake' ),
			new License_Gate(
				function (): bool {
					return $this->licensed;
				}
			),
			function ( string $line ): void {
				$this->logged[] = $line;
			},
			$this->gate
		);

		try {
			$ajax->{$handler}();
		} catch ( Json_Answer $answer ) {
			return $answer;
		}

		$this->fail( 'The handler sent no answer.' );
	}

	/**
	 * An adapter's allowed actions that answer one list for every order.
	 *
	 * @param string[] $list Allowed actions.
	 * @return Posting_Allowed_Actions
	 */
	private function allowed( array $list ): Posting_Allowed_Actions {
		$allowed = \Mockery::mock( Posting_Allowed_Actions::class );
		$allowed->shouldReceive( 'allowed_posting_actions' )->andReturn( $list );

		return $allowed;
	}

	/**
	 * Adds the account whose owner stamp is `cabinet-1`.
	 *
	 * @param bool                $enabled  Whether it is switched on.
	 * @param array<string,mixed> $settings Settings.
	 * @return void
	 */
	private function add_account( bool $enabled, array $settings ): void {
		$this->accounts->save( new Account( 0, 'fake', 'Основной', $enabled, [ 'cabinet_ref' => 'cabinet-1' ], null, $settings ) );
	}

	/**
	 * Registers an order double.
	 *
	 * @param int    $id       Order id.
	 * @param string $owner    Owner stamp.
	 * @param string $posting  Posting number.
	 * @param bool   $finished Whether the posting is finished.
	 * @return void
	 */
	private function add_order( int $id, string $owner, string $posting, bool $finished ): void {
		$meta  = [
			Fake_Order_Meta::CABINET                => $owner,
			Fake_Order_Canceller::META_POSTING      => $posting,
			Fake_Order_Canceller::META_FINISHED     => $finished ? '1' : '0',
		];
		$order = \Mockery::mock( '\WC_Order' );

		$order->shouldReceive( 'get_id' )->andReturn( $id );
		$this->fake_cancel_meta( $order, $id );
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			static function ( $key ) use ( $meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		$order->shouldReceive( 'add_order_note' )->andReturnUsing(
			function ( $note ) {
				$this->notes[] = $note;

				return 1;
			}
		);

		$this->orders[ $id ] = $order;
	}
}
