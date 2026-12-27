<?php
/**
 * Both cancellation entry points use real CPT and HPOS metadata and MariaDB/MySQL locks.
 *
 * @package Woodev\Tests\Integration\Marketplace
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Guard\Admin_Guard;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Ajax;
use Woodev\Framework\Marketplace\Admin\Order\Cancel_Refused;
use Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Cancel;
use Woodev\Framework\Marketplace\Admin\Product\Screen_Names;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Shipping\Order\Order_Lock;
use Woodev\Tests\Integration\TestCase;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Fake_Order_Canceller;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Fake_Reasonless_Canceller;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Account_Store;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Order_Meta;

final class ReasonlessCancellationTest extends TestCase {
	private const SCOPE = 'mp_cancel';
	private const POSTING = 'offline-posting';

	/** @var Fake_Reasonless_Canceller */
	private $adapter;
	/** @var Account */
	private $account;
	/** @var Fake_Account_Store */
	private $accounts;
	/** @var Site_Orders_Cancel */
	private $table;
	/** @var \wpdb|null */
	private $other;

	protected function setUp(): void {
		parent::setUp();
		add_filter( 'pre_wp_mail', '__return_true' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->adapter  = new Fake_Reasonless_Canceller();
		$this->account  = new Account( 1, 'offline', 'Fixture', true, [ 'cabinet_ref' => 'offline-cabinet' ], null, [] );
		$this->accounts = new Fake_Account_Store();
		$this->accounts->save( $this->account );
		$this->table = new Site_Orders_Cancel( $this->adapter, new License_Gate( '__return_true' ), 'Offline' );
	}

	protected function tearDown(): void {
		if ( null !== $this->other ) {
			$this->other->close();
		}
		wp_set_current_user( 0 );
		remove_filter( 'pre_wp_mail', '__return_true' );
		parent::tearDown();
	}

	public static function datastores(): array {
		return [ 'CPT' => [ false ], 'HPOS' => [ true ] ];
	}

	private function order( bool $hpos ): \WC_Order {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		if ( $hpos !== \Woodev_Plugin_Compatibility::is_hpos_enabled() ) {
			update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		}
		$this->assertSame( $hpos, \Woodev_Plugin_Compatibility::is_hpos_enabled() );

		$order = wc_create_order();
		$order->set_status( 'processing' );
		$order->update_meta_data( Fake_Order_Canceller::META_POSTING, self::POSTING );
		$order->update_meta_data( Fake_Order_Meta::CABINET, 'offline-cabinet' );
		$order->save();
		return $order;
	}

	private static function fresh( int $id ): \WC_Order {
		wp_cache_flush();
		return wc_get_order( $id );
	}

	private function cancel( int $id ): void {
		$this->table->cancel( $this->account, self::fresh( $id ), 0, '' );
	}

	private function refused( int $id, int $status ): string {
		try {
			$this->cancel( $id );
		} catch ( Cancel_Refused $refusal ) {
			$this->assertSame( $status, $refusal->status() );
			return $refusal->getMessage();
		}
		$this->fail( 'The table sent a cancellation instead of refusing.' );
	}

	private function ajax( int $id ): array {
		self::fresh( $id );
		$names  = new Screen_Names( 'offline', 'Offline' );
		$ajax   = new Cancel_Ajax( new Admin_Guard(), $this->accounts, new Fake_Order_Meta(), $this->adapter, $names, new License_Gate( '__return_true' ), '__return_null' );
		$posted = $_POST;
		$_POST  = [ 'order_id' => (string) $id, 'nonce' => wp_create_nonce( $names->cancel_nonce( $id ) ) ];
		$die    = static fn() => static function (): void {
			throw new \RuntimeException( 'Cancellation AJAX completed' );
		};
		$header = static fn(): string => 'X-Fixture-Status: captured';
		add_filter( 'status_header', $header );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die );
		ob_start();
		try {
			$ajax->handle_cancel();
			$this->fail( 'The order screen sent no answer.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Cancellation AJAX completed', $error->getMessage() );
			return json_decode( ob_get_contents(), true, 512, JSON_THROW_ON_ERROR );
		} finally {
			ob_end_clean();
			remove_filter( 'wp_die_ajax_handler', $die );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'status_header', $header );
			$_POST = $posted;
		}
	}

	/** @dataProvider datastores */
	public function test_ambiguous_attempts_survive_reload_and_a_stale_open_observation( bool $hpos ): void {
		foreach ( [ new Cancel_Refused( 'Ambiguous fixture refusal', 502 ), new \RuntimeException( 'Fixture transport failed' ) ] as $index => $failure ) {
			$order = $this->order( $hpos );
			$id    = $order->get_id();
			$this->adapter->failure = $failure;
			$this->assertFalse( $this->ajax( $id )['success'] );
			$pending = $this->refused( $id, 409 );
			$this->assertStringContainsString( 'ещё не подтверждён', $pending );
			$this->assertSame( $pending, $this->ajax( $id )['data']['message'] );

			$observed = self::fresh( $id );
			$this->assertSame( 'processing', $observed->get_status() );
			$observed->update_meta_data( Fake_Order_Canceller::META_FINISHED, '1' );
			$observed->set_status( 'cancelled' );
			$observed->save();
			$this->assertStringContainsString( 'уже завершено или отменено', $this->refused( $id, 409 ) );

			$observed = self::fresh( $id );
			$observed->update_meta_data( Fake_Order_Canceller::META_FINISHED, '0' );
			$observed->set_status( 'processing' );
			$observed->save();
			$this->assertSame( $pending, $this->ajax( $id )['data']['message'] );
			$this->assertCount( $index + 1, $this->adapter->cancelled );
			$this->assertCount( $index + 1, $this->adapter->refreshed );
		}
	}

	/** @dataProvider datastores */
	public function test_confirmed_refusal_releases_but_accepted_send_holds( bool $hpos ): void {
		$id = $this->order( $hpos )->get_id();
		$this->adapter->failure = new Cancel_Refused( 'Confirmed fixture refusal', 422 );
		$this->assertSame( 'Confirmed fixture refusal', $this->refused( $id, 422 ) );
		$this->assertTrue( $this->ajax( $id )['success'] );
		$this->assertStringContainsString( 'ещё не подтверждён', $this->refused( $id, 409 ) );
		$this->assertCount( 2, $this->adapter->cancelled );
		$this->assertCount( 1, $this->adapter->refreshed );
	}

	/** @dataProvider datastores */
	public function test_the_lock_rechecks_posting_identity_on_a_stale_order_object( bool $hpos ): void {
		$stale = $this->order( $hpos );
		$id    = $stale->get_id();
		$this->assertSame( self::POSTING, $stale->get_meta( Fake_Order_Canceller::META_POSTING ) );
		$current = self::fresh( $id );
		$current->update_meta_data( Fake_Order_Canceller::META_POSTING, 'replacement-posting' );
		$current->save_meta_data();

		try {
			$this->table->cancel( $this->account, $stale, 0, '' );
			$this->fail( 'A stale posting identity must not reach the sender.' );
		} catch ( Cancel_Refused $refusal ) {
			$this->assertSame( 409, $refusal->status() );
			$this->assertSame( [], $this->adapter->cancelled );
		}
		$this->cancel( $id );
		$this->assertSame( [ [ 1, 'replacement-posting', 0, '' ] ], $this->adapter->cancelled );
	}

	private function other_lock( string $operation, int $id ): string {
		$this->other = $this->other ?? new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		return (string) $this->other->get_var( $this->other->prepare( 'SELECT ' . $operation, Order_Lock::name( self::SCOPE, $id ) ) );
	}

	/** @dataProvider datastores */
	public function test_contention_and_loss_before_remote_send_leave_the_other_lock_intact( bool $hpos ): void {
		global $wpdb;

		$id       = $this->order( $hpos )->get_id();
		$original = $wpdb;
		$owner    = (int) $original->get_var( 'SELECT CONNECTION_ID()' );
		$this->assertTrue( Order_Lock::acquire( self::SCOPE, $id, 0 ) );
		try {
			$this->refused( $id, 409 );
			$this->assertTrue( Order_Lock::is_held( self::SCOPE, $id, $owner ), 'A borrowed lock is still owned by its caller.' );
		} finally {
			Order_Lock::release( self::SCOPE, $id );
		}

		$this->assertSame( '1', $this->other_lock( 'GET_LOCK(%s, 0)', $id ) );
		$this->assertFalse( Order_Lock::is_held( self::SCOPE, $id ) );
		$this->refused( $id, 409 );
		$this->assertSame( '1', $this->other_lock( 'RELEASE_LOCK(%s)', $id ) );
		$this->assertSame( [], $this->adapter->cancelled );

		$lose = function ( int $meta_id, int $order_id, string $key ) use ( $id ): void {
			if ( $id === $order_id && 0 === strpos( $key, '_woodev_mp_cancel_receipt_' ) ) {
				$this->assertTrue( Order_Lock::is_held( self::SCOPE, $id ) );
				Order_Lock::release( self::SCOPE, $id );
				$this->assertSame( '1', $this->other_lock( 'GET_LOCK(%s, 0)', $id ) );
			}
		};
		add_action( 'added_order_meta', $lose, 10, 3 );
		try {
			$this->cancel( $id );
			$this->fail( 'The lost lock must stop the remote send.' );
		} catch ( Persistence_Exception $error ) {
			$this->assertSame( [], $this->adapter->cancelled );
		} finally {
			remove_action( 'added_order_meta', $lose, 10 );
		}

		// If wpdb switches connections before releasing, the old connection id must still fence that statement.
		$this->other->prefix = $original->prefix;
		$wpdb                = $this->other;
		try {
			$this->assertFalse( Order_Lock::is_held( self::SCOPE, $id, $owner ) );
			Order_Lock::release( self::SCOPE, $id, $owner );
			$this->assertTrue( Order_Lock::is_held( self::SCOPE, $id ) );
		} finally {
			$wpdb = $original;
		}
		$this->assertSame( '1', $this->other_lock( 'RELEASE_LOCK(%s)', $id ) );
		$this->cancel( $id );
		$this->assertCount( 1, $this->adapter->cancelled, 'A proven unsent attempt leaves no active receipt.' );
	}

	/** @dataProvider datastores */
	public function test_nested_send_never_reacquires_the_active_connection_lock( bool $hpos ): void {
		$id = $this->order( $hpos )->get_id();
		$this->adapter->on_cancel = function () use ( $id ): void {
			$acquisitions = 0;
			$count = static function ( string $query ) use ( &$acquisitions ): string {
				if ( false !== strpos( $query, 'GET_LOCK(' ) ) {
					++$acquisitions;
				}
				return $query;
			};
			add_filter( 'query', $count );
			try {
				$this->refused( $id, 409 );
				$this->assertSame( 0, $acquisitions );
				$this->assertTrue( Order_Lock::is_held( self::SCOPE, $id ) );
			} finally {
				remove_filter( 'query', $count );
			}
		};
		$this->cancel( $id );
		$this->assertCount( 1, $this->adapter->cancelled );
		$this->assertFalse( Order_Lock::is_held( self::SCOPE, $id ) );
	}
}
