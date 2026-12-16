<?php
/**
 * Versioned single-order imports through the WooCommerce CRUD stores and the real claim SQL.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Flows\Wc_Order_Store;
use Woodev\Framework\Marketplace\Orders\Order_Claim_Exception;
use Woodev\Framework\Marketplace\Orders\Order_DTO;
use Woodev\Framework\Marketplace\Orders\Order_Line;
use Woodev\Framework\Marketplace\Orders\Order_Registry;
use Woodev\Framework\Marketplace\Orders\Registry_Order_Writer;
use Woodev\Framework\Marketplace\Orders\Status_Map;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Framework\Marketplace\Sync\Stock_Transaction;
use Woodev\Tests\Integration\TestCase;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Order_Meta;

class VersionedOrderWriterTest extends TestCase {
	private const OLDER = '2026-12-16T10:00:00Z';
	private const NEWER = '2026-12-16T10:00:00.500Z';
	private const EQUAL = '2026-12-16T13:00:00.500+03:00';

	private $original_db;
	private $orders = [];
	private $hpos = false;
	private $conn;
	private $other;
	private $table;
	private $now;
	private $store;
	private $map;

	protected function setUp(): void {
		parent::setUp();

		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		global $wpdb;
		$this->original_db = $wpdb;
		$this->conn        = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->other       = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		// Commit on two physical connections, outside WP's test transaction.
		foreach ( [ $this->conn, $this->other ] as $db ) {
			$db->set_prefix( $wpdb->prefix );
			foreach ( get_object_vars( $wpdb ) as $name => $value ) {
				if ( is_string( $value ) && 0 === strpos( $value, $wpdb->prefix ) && ! isset( $db->$name ) ) {
					$db->$name = $value;
				}
			}
		}

		$schema = new Schema( 'versionfixture' );
		$this->table = $schema->table_name( 'postings', $wpdb->prefix );
		$this->assertNotFalse( $this->conn->query( $schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() )[ $this->table ] ) );

		$this->now   = strtotime( '2026-12-16T12:00:00Z' );
		$meta = new Fake_Order_Meta();
		$meta->scope_identity_by_account = true;
		$this->store = new Wc_Order_Store( $meta );
		$this->map   = new Status_Map();
		$wpdb        = $this->conn;
		wp_cache_flush();
		add_action( 'woocommerce_new_order', [ $this, 'remember_order' ] );
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'selected_store' ] );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', [ $this, 'disabled' ] );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	protected function tearDown(): void {
		try {
			foreach ( $this->orders as $id ) {
				$order = wc_get_order( $id );
				if ( $order instanceof \WC_Order ) {
					$order->delete( true );
				}
			}
			$this->conn->query( $this->conn->prepare( 'DROP TABLE IF EXISTS %i', $this->table ) );
		} finally {
			remove_action( 'woocommerce_new_order', [ $this, 'remember_order' ] );
			remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'selected_store' ] );
			remove_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', [ $this, 'disabled' ] );
			remove_filter( 'pre_wp_mail', '__return_true' );
			$GLOBALS['wpdb'] = $this->original_db;
			$this->other->close();
			$this->conn->close();
			wp_cache_flush();

			parent::tearDown();
		}
	}

	public function remember_order( int $id ): void {
		$this->orders[] = $id;
	}

	public function selected_store(): string {
		return $this->hpos ? 'yes' : 'no';
	}

	public function disabled(): string {
		return 'no';
	}

	public function datastores(): array {
		return [ 'HPOS' => [ true ], 'CPT' => [ false ] ];
	}

	/** @dataProvider datastores */
	public function test_stale_and_equal_instants_leave_the_entire_order_and_registry_untouched( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$writer = $this->writer( $this->conn );
		$order  = $writer->upsert_versioned( $this->dto( self::NEWER, 3 ), $this->map );
		$id     = $order->get_id();
		$order->set_status( 'on-hold' );
		$order->update_meta_data( 'merchant_note', 'keep' );
		$order->save();

		$expected_order = $this->order_data( $id );
		$expected_row   = $this->row();
		$this->assertSame( '2026-12-16T10:00:00.500000+00:00', $expected_row['snapshot_version'] );
		$this->assertSame( 'fresh', $expected_row['scheme'] );
		$this->assertSame( '2026-12-16 10:03:00', $expected_row['processing_since'] );

		$this->now += 5; // An accidental re-record would also change refreshed_at.
		$saves = 0;
		$count = static function () use ( &$saves ): void {
			++$saves;
		};
		add_action( 'woocommerce_before_order_object_save', $count );
		try {
			foreach ( [ self::OLDER, self::EQUAL ] as $version ) {
				$ignored = $writer->upsert_versioned( $this->dto( $version, 1, Status_Map::CANCELLED ), $this->map );
				$this->assertSame( $id, $ignored->get_id() );
				$this->assertSame( $expected_order, $this->order_data( $id ) );
				$this->assertSame( $expected_row, $this->row() );
			}
			$this->assertSame( 0, $saves );
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $count );
		}

		// The same purchase key is independent in another account.
		$other = $writer->upsert_versioned( $this->dto( self::OLDER, 1, Status_Map::CANCELLED, 8 ), $this->map );
		$this->assertNotSame( $id, $other->get_id() );
		$this->assertSame( 'cancelled', $other->get_status() );
		$this->assertSame( $expected_row, $this->row() );

		$later = $writer->upsert_versioned( $this->dto( '2026-12-16T10:01:00Z', 4 ), $this->map );
		$this->assertSame( $id, $later->get_id() );
		$this->assertSame( 'on-hold', $later->get_status(), 'An accepted refresh with the same remote status preserves the manual status.' );
		$this->assertSame( 'keep', $later->get_meta( 'merchant_note' ) );
		$items = $later->get_items();
		$this->assertSame( 4, (int) reset( $items )->get_quantity() );
	}

	/** @dataProvider datastores */
	public function test_legacy_rows_and_provisional_orders_can_take_their_first_version( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$writer = $this->writer( $this->conn );

		$original = $writer->upsert( $this->dto( null, 3 ), $this->map );
		$legacy   = $writer->upsert( $this->dto( self::OLDER, 1, Status_Map::CANCELLED ), $this->map );
		$this->assertSame( $original->get_id(), $legacy->get_id() );
		$this->assertSame( 'cancelled', $legacy->get_status() );
		$this->assertNull( $this->row()['snapshot_version'] );
		$this->assertSame( 1, $this->conn->update( $this->table, [ 'snapshot_version' => '' ], [ 'account_id' => 7 ] ) );
		$this->assertSame( $legacy->get_id(), $writer->upsert_versioned( $this->dto( self::NEWER, 2 ), $this->map )->get_id() );

		$partial = $this->dto( self::NEWER, 2, Status_Map::NEW, 8 );
		$this->registry( $this->conn )->reserve( $partial->account_id(), $partial->group_key() );
		$orphan = $this->store->create( $partial );
		$this->assertTrue( $this->store->is_provisional( $orphan ) );
		$adopted = $writer->upsert_versioned( $partial, $this->map );
		$this->assertSame( $orphan->get_id(), $adopted->get_id() );
		$this->assertFalse( $this->store->is_provisional( $adopted ) );

		$this->expectException( \InvalidArgumentException::class );
		try {
			$writer->upsert_versioned( $this->dto( null, 1, Status_Map::NEW, 9 ), $this->map );
		} finally {
			$this->assertNull( $this->row( 9 ) );
		}
	}

	/** @dataProvider datastores */
	public function test_retries_serialize_against_an_in_progress_wc_save_even_after_lease_expiry( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$first  = $this->writer( $this->conn );
		$first->upsert_versioned( $this->dto( '2026-12-16T09:00:00Z', 1 ), $this->map );

		$during_save = function () use ( &$during_save ): void {
			remove_action( 'woocommerce_before_order_object_save', $during_save );
			$this->now += Order_Registry::CLAIM_TTL + 1;
			try {
				$this->upsert_on_other( $this->dto( self::NEWER, 3 ), $this->map );
				$this->fail( 'The second connection must not take over while the WC save is in progress.' );
			} catch ( Order_Claim_Exception $e ) {
				$this->assertSame( Order_Claim_Exception::BUSY, $e->reason() );
			}
		};
		add_action( 'woocommerce_before_order_object_save', $during_save );
		try {
			$id = $first->upsert_versioned( $this->dto( self::OLDER, 2 ), $this->map )->get_id();
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $during_save );
		}

		$this->assertSame( '2026-12-16T10:00:00.000000+00:00', $this->row()['snapshot_version'] );
		$this->assertSame( $id, $this->upsert_on_other( $this->dto( self::NEWER, 3 ), $this->map )->get_id() );
		$expected = $this->order_data( $id );
		$row      = $this->row();
		$first->upsert_versioned( $this->dto( self::OLDER, 2 ), $this->map );
		$this->assertSame( $expected, $this->order_data( $id ) );
		$this->assertSame( $row, $this->row() );
		$this->assertSame( 3, json_decode( $row['lines'], true )[0]['qty_seen'] );
	}

	/** @dataProvider datastores */
	public function test_a_writer_that_loses_the_lock_before_update_cannot_overwrite_the_winner( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$id     = $this->upsert_on_other( $this->dto( '2026-12-16T09:00:00Z', 1 ), $this->map )->get_id();

		$takeover = function ( string $point ): void {
			$this->assertSame( 'before_update', $point );
			$this->now += Order_Registry::CLAIM_TTL + 1;
			// Simulate the advisory lock disappearing on reconnect, apart from the WC connection.
			$this->assertSame( '1', (string) $this->conn->get_var( 'SELECT RELEASE_ALL_LOCKS()' ) );
			$this->upsert_on_other( $this->dto( self::NEWER, 3 ), $this->map );
		};

		try {
			$this->writer( $this->conn, $takeover )->upsert_versioned( $this->dto( self::OLDER, 2, Status_Map::CANCELLED ), $this->map );
			$this->fail( 'The first writer must stop before saving.' );
		} catch ( Order_Claim_Exception $e ) {
			$this->assertTrue( $e->needs_retry() );
		}
		$order = wc_get_order( $id );
		$this->assertSame( 'processing', $order->get_status() );
		$items = $order->get_items();
		$this->assertSame( 3, (int) reset( $items )->get_quantity() );
		$this->assertSame( '2026-12-16T10:00:00.500000+00:00', $this->row()['snapshot_version'] );
	}

	/** @dataProvider datastores */
	public function test_a_writer_that_loses_the_lock_at_record_cannot_replace_the_winners_registry_state( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$id     = $this->upsert_on_other( $this->dto( '2026-12-16T09:00:00Z', 1 ), $this->map )->get_id();
		$saved  = null;

		$takeover = function ( string $sql ) use ( &$takeover, &$saved ): string {
			if ( 0 !== strpos( $sql, 'UPDATE `' . $this->table . '` SET status_raw =' ) ) {
				return $sql;
			}
			remove_filter( 'query', $takeover );
			$this->now += Order_Registry::CLAIM_TTL + 1;
			$this->assertSame( '1', (string) $this->conn->get_var( 'SELECT RELEASE_ALL_LOCKS()' ) );
			$this->upsert_on_other( $this->dto( self::NEWER, 3 ), $this->map );
			$saved = $this->row();

			return $sql;
		};

		add_filter( 'query', $takeover );
		try {
			$this->writer( $this->conn )->upsert_versioned( $this->dto( self::OLDER, 2 ), $this->map );
			$this->fail( 'The first writer must report the failed fenced record.' );
		} catch ( Order_Claim_Exception $e ) {
			$this->assertSame( Order_Claim_Exception::STALE, $e->reason() );
		} finally {
			remove_filter( 'query', $takeover );
		}

		$this->assertSame( $saved, $this->row() );
		$this->assertSame( '2026-12-16T10:00:00.500000+00:00', $saved['snapshot_version'] );
		$items = wc_get_order( $id )->get_items();
		$this->assertSame( 3, (int) reset( $items )->get_quantity() );
	}

	public function disconnect_cases(): array {
		return [
			'HPOS takeover' => [ true, true ],
			'CPT takeover'  => [ false, true ],
			'HPOS retry'    => [ true, false ],
			'CPT retry'     => [ false, false ],
		];
	}

	/** @dataProvider disconnect_cases */
	public function test_wpdb_reconnect_cannot_replay_a_stale_update_and_latest_converges( bool $hpos, bool $contended ): void {
		$this->use_datastore( $hpos );
		if ( getenv( 'WOODEV_TEST_EMPTY_SQL_MODE' ) ) {
			$this->assertSame( '1', (string) $this->conn->get_var( "SELECT @@GLOBAL.sql_mode = ''" ) );
			$this->assertSame( '1', (string) $this->conn->get_var( "SELECT @@SESSION.sql_mode = ''" ) );
			$this->assertSame( '1', (string) $this->other->get_var( "SELECT @@SESSION.sql_mode = ''" ) );
		}
		try {
			$this->assertSame( $hpos, \Woodev_Plugin_Compatibility::is_hpos_enabled() );
			$meta = new Fake_Order_Meta();
			$meta->scope_identity_by_account = true;
			$product = new \WC_Product_Simple();
			$product->set_regular_price( '10' );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 10 );
			$product->save();
			$meta->products['fixture'] = $product;
			$this->store = new Wc_Order_Store( $meta );
			$first       = $this->writer( $this->conn );
			$latest      = $this->dto( self::NEWER, 3, Status_Map::DELIVERED );
			$id          = $first->upsert_versioned( $this->dto( '2026-12-16T09:00:00Z', 1 ), $this->map )->get_id();
			$this->assertSame( 9, (int) wc_get_product( $product->get_id() )->get_stock_quantity() );
			$wc_table    = $hpos ? $this->conn->prefix . 'wc_orders' : $this->conn->posts;
			$killed      = false;
			$interrupt   = function ( string $sql ) use ( $wc_table, $id, $latest, $contended, &$interrupt, &$killed ): string {
				if ( 1 !== preg_match( '/^\s*(?:UPDATE|INSERT INTO) `?' . preg_quote( $wc_table, '/' ) . '`?\s/i', $sql ) || false === strpos( $sql, 'wc-cancelled' ) ) {
					return $sql;
				}

				remove_filter( 'query', $interrupt );
				$connection_id = (int) $this->conn->get_var( 'SELECT CONNECTION_ID()' );
				$this->assertGreaterThan( 0, $connection_id );
				$this->assertNotFalse( $this->other->query( 'KILL CONNECTION ' . $connection_id ) );
				$killed = true;
				$this->now += Order_Registry::CLAIM_TTL + 1;
				if ( ! $contended ) {
					return $sql;
				}
				// The winner is a different request. It does not inherit A's temporary stock suppression.
				$stock_hook = 'woocommerce_payment_complete_reduce_order_stock';
				$stock_gate = $GLOBALS['wp_filter'][ $stock_hook ];
				unset( $GLOBALS['wp_filter'][ $stock_hook ] );
				try {
					wp_cache_flush();
					$this->assertSame( $id, $this->upsert_on_other( $latest, $this->map )->get_id() );
				} finally {
					$GLOBALS['wp_filter'][ $stock_hook ] = $stock_gate;
				}

				// Return A's actual WC UPDATE to wpdb. Core would reissue it after reconnecting.
				return $sql;
			};

			add_filter( 'query', $interrupt );
			try {
				$first->upsert_versioned( $this->dto( self::OLDER, 2, Status_Map::CANCELLED ), $this->map );
				$this->fail( 'The interrupted writer must request a retry.' );
			} catch ( Order_Claim_Exception $e ) {
				$this->assertSame( Order_Claim_Exception::STALE, $e->reason() );
			} finally {
				remove_filter( 'query', $interrupt );
			}

			$this->assertTrue( $killed, 'The fixture disconnected inside the WC save.' );
			wp_cache_flush();
			if ( ! $contended ) {
				$this->assertSame( '2026-12-16T09:00:00.000000+00:00', $this->row()['snapshot_version'] );
				$this->assertSame( $id, $first->upsert_versioned( $latest, $this->map )->get_id() );
			}
			$actual = wc_get_order( $id );
			$this->assertInstanceOf( \WC_Order::class, $actual );
			$this->assertSame( 'completed', $actual->get_status(), 'A cannot replay its cancelled status over the committed winner.' );
			$items = $actual->get_items();
			$this->assertSame( 3, (int) reset( $items )->get_quantity() );
			$this->assertSame( 7, (int) wc_get_product( $product->get_id() )->get_stock_quantity() );
			$before = $this->order_data( $id );
			$row    = $this->row();
			$this->assertSame( '2026-12-16T10:00:00.500000+00:00', $row['snapshot_version'] );
			$this->now += 5;
			$first->upsert_versioned( $latest, $this->map );
			$this->assertSame( $before, $this->order_data( $id ) );
			$this->assertSame( $row, $this->row() );
		} finally {
			if ( isset( $product ) ) {
				$product->delete( true );
			}
		}
	}

	public function provisional_cases(): array {
		return [
			'HPOS discard' => [ true, false ],
			'HPOS adopt'   => [ true, true ],
			'CPT discard'  => [ false, false ],
			'CPT adopt'    => [ false, true ],
		];
	}

	/** @dataProvider provisional_cases */
	public function test_lock_loss_before_attach_respects_provisional_adoption( bool $hpos, bool $adopt ): void {
		$this->use_datastore( $hpos );
		$older       = $this->dto( self::OLDER, 1 );
		$latest      = $this->dto( self::NEWER, 3 );
		$provisional = 0;
		$interrupt   = function ( string $sql ) use ( $older, $latest, $adopt, &$interrupt, &$provisional ): string {
			if ( 0 !== strpos( $sql, 'UPDATE `' . $this->table . '` SET wc_order_id =' ) ) {
				return $sql;
			}
			remove_filter( 'query', $interrupt );
			$found = $this->store->find( $older );
			$this->assertTrue( $this->store->is_provisional( $found ) );
			$provisional = $found->get_id();
			$this->assertSame( '1', (string) $this->conn->get_var( 'SELECT RELEASE_ALL_LOCKS()' ) );
			$this->now += Order_Registry::CLAIM_TTL + 1;
			if ( $adopt ) {
				$registered = $this->upsert_on_other( $latest, $this->map );
				$this->assertSame( $provisional, $registered->get_id() );
			}

			return $sql;
		};

		add_filter( 'query', $interrupt );
		try {
			$this->writer( $this->conn )->upsert_versioned( $older, $this->map );
			$this->fail( 'A lost attach must be retryable.' );
		} catch ( Order_Claim_Exception $e ) {
			$this->assertSame( Order_Claim_Exception::BUSY, $e->reason() );
		} finally {
			remove_filter( 'query', $interrupt );
		}
		$this->assertGreaterThan( 0, $provisional );
		if ( $adopt ) {
			$this->assertFalse( $this->store->is_provisional( $this->store->get( $provisional ) ) );
			$this->assertSame( (string) $provisional, (string) $this->row()['wc_order_id'] );
		} else {
			$this->assertNull( $this->store->get( $provisional ) );
			$this->assertNull( $this->row()['wc_order_id'] );
			$this->assertNotSame( $provisional, $this->upsert_on_other( $latest, $this->map )->get_id() );
		}
	}

	/** @dataProvider datastores */
	public function test_failure_after_record_keeps_the_committed_version_and_the_retry_is_a_no_op( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$interrupt = static function ( string $sql ) use ( &$interrupt ): string {
			if ( 0 === strpos( $sql, 'SELECT RELEASE_LOCK(' ) ) {
				remove_filter( 'query', $interrupt );
				throw new \RuntimeException( 'Interrupted after recording the version.' );
			}

			return $sql;
		};
		$latest = $this->dto( self::NEWER, 3 );
		add_filter( 'query', $interrupt );
		try {
			$this->writer( $this->conn )->upsert_versioned( $latest, $this->map );
			$this->fail( 'The fixture must interrupt the writer after recording.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Interrupted after recording the version.', $e->getMessage() );
		} finally {
			remove_filter( 'query', $interrupt );
		}

		$row    = $this->row();
		$id     = (int) $row['wc_order_id'];
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( '2026-12-16T10:00:00.500000+00:00', $row['snapshot_version'] );
		$before = $this->order_data( $id );
		$this->now += 5;
		$this->assertSame( $id, $this->upsert_on_other( $latest, $this->map )->get_id() );
		$this->assertSame( $before, $this->order_data( $id ) );
		$this->assertSame( $row, $this->row() );
	}

	public function test_versioned_store_requires_the_claim_connection_and_legacy_still_accepts_a_separate_registry(): void {
		$this->use_datastore( false );
		$writer = $this->writer( $this->other );
		$dto    = $this->dto( self::NEWER, 3 );

		try {
			$writer->upsert_versioned( $dto, $this->map );
			$this->fail( 'A separate registry connection cannot fence the WooCommerce save.' );
		} catch ( \LogicException $e ) {
			$this->assertStringContainsString( 'WooCommerce database connection', $e->getMessage() );
		}
		$this->assertNull( $this->row() );
		$this->assertNull( $this->store->find( $dto ) );
		$this->assertSame( 'processing', $writer->upsert( $dto, $this->map )->get_status() );
		$this->assertNull( $this->row()['snapshot_version'] );
	}

	/** @dataProvider datastores */
	public function test_failed_core_reconnect_keeps_the_retryable_error( bool $hpos ): void {
		$this->use_datastore( $hpos );
		$writer = $this->writer( $this->conn );
		$id     = $writer->upsert_versioned( $this->dto( self::OLDER, 1 ), $this->map )->get_id();
		$driver = new \mysqli_driver();
		$mode   = $driver->report_mode;
		$host   = $this->conn->__get( 'dbhost' );

		$disconnect = function () use ( &$disconnect ): void {
			remove_action( 'woocommerce_before_order_object_save', $disconnect );
			$connection_id = (int) $this->conn->get_var( 'SELECT CONNECTION_ID()' );
			$this->assertGreaterThan( 0, $connection_id );
			$this->assertNotFalse( $this->other->query( 'KILL CONNECTION ' . $connection_id ) );

			// A refused connection on the fixture container's own loopback leaves core wpdb without a handle.
			$this->conn->__set( 'dbhost', '127.0.0.1:1' );
			$this->assertFalse( @$this->conn->db_connect( false ) );
			$this->assertNull( $this->conn->__get( 'dbh' ) );
		};
		// WooCommerce can prepare a statement before wpdb's query filter aborts it.
		$this->setExpectedIncorrectUsage( 'wpdb' );
		add_action( 'woocommerce_before_order_object_save', $disconnect );

		try {
			$writer->upsert_versioned( $this->dto( self::NEWER, 3 ), $this->map );
			$this->fail( 'The unavailable connection must abort the save.' );
		} catch ( Order_Claim_Exception $failure ) {
			$this->assertSame( Order_Claim_Exception::STALE, $failure->reason() );
			$this->assertTrue( $failure->needs_retry() );
			$this->assertSame( $mode, $driver->report_mode );
			$this->assertNull( $this->conn->__get( 'dbh' ), 'Guard cleanup must leave failed connection recovery to the caller.' );
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $disconnect );
			$this->conn->__set( 'dbhost', $host );
			$this->assertTrue( $this->conn->db_connect( false ) );
		}

		$this->assertSame( '2026-12-16T10:00:00.000000+00:00', $this->row()['snapshot_version'] );
		$this->now += Order_Registry::CLAIM_TTL + 1;
		$order = $writer->upsert_versioned( $this->dto( self::NEWER, 3 ), $this->map );
		$this->assertSame( $id, $order->get_id() );
		$items = $order->get_items();
		$this->assertSame( 3, (int) reset( $items )->get_quantity() );
	}

	public function test_disconnect_during_stock_rollback_invalidates_cache_and_rethrows_the_original_failure(): void {
		$product = new \WC_Product_Simple();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$id       = $product->save();
		$original = Order_Claim_Exception::stale( 'fixture-stock' );

		try {
			$this->store->with_write_fence(
				$this->conn,
				'fixture-stock',
				function () use ( $id, $original ): \WC_Order {
					$transaction = new Stock_Transaction( $this->conn );
					return $transaction->run(
						function () use ( $id, $original ): void {
							update_post_meta( $id, '_stock', 7 );
							$this->assertSame( '7', (string) get_post_meta( $id, '_stock', true ) );
							$this->assertNotFalse( wp_cache_get( $id, 'post_meta' ) );
							$connection_id = (int) $this->conn->get_var( 'SELECT CONNECTION_ID()' );
							$this->assertGreaterThan( 0, $connection_id );
							$this->assertNotFalse( $this->other->query( 'KILL CONNECTION ' . $connection_id ) );
							throw $original;
						},
						[ $id ]
					);
				}
			);
			$this->fail( 'The stock transaction must rethrow the original error.' );
		} catch ( Order_Claim_Exception $failure ) {
			$this->assertSame( $original, $failure );
			$this->assertFalse( Stock_Transaction::is_running() );
			$this->assertFalse( wp_cache_get( $id, 'post_meta' ) );
			$this->assertSame( 10, (int) wc_get_product( $id )->get_stock_quantity() );
		} finally {
			$product->delete( true );
		}
	}

	private function use_datastore( bool $hpos ): void {
		$this->hpos = $hpos;
		$this->assertSame( $hpos, \Woodev_Plugin_Compatibility::is_hpos_enabled() );
	}

	private function dto( ?string $version, int $qty, string $status = Status_Map::NEW, int $account = 7 ): Order_DTO {
		$dates = [ 'processing_since' => sprintf( '2026-12-16T10:%02d:00Z', $qty ) ];
		if ( null !== $version ) {
			$dates['updated_at'] = $version;
		}
		$line = new Order_Line( 'fixture', [ 'sku' => '42' ], $qty, Money::of( 10000 * $qty, 'RUB' ), 'Fixture item' );
		$dto  = new Order_DTO( $account, 'fixture-purchase', '', $status, $status, [ $line ], [], null, $dates );

		return $dto->with_scheme( $qty >= 3 ? 'fresh' : 'old' );
	}

	private function writer( \wpdb $db, ?callable $checkpoint = null ): Registry_Order_Writer {
		return new Registry_Order_Writer( $this->registry( $db ), $this->store, static function (): string {
			return 'processing';
		}, null, null, $checkpoint );
	}

	private function upsert_on_other( Order_DTO $dto, Status_Map $map ): \WC_Order {
		$GLOBALS['wpdb'] = $this->other;
		try {
			wp_cache_flush();
			return $this->writer( $this->other )->upsert_versioned( $dto, $map );
		} finally {
			$GLOBALS['wpdb'] = $this->conn;
			wp_cache_flush();
		}
	}

	private function registry( \wpdb $db ): Order_Registry {
		return new Order_Registry( $db, $this->table, function (): int {
			return $this->now;
		} );
	}

	private function row( int $account = 7 ): ?array {
		return $this->conn->get_row( $this->conn->prepare( 'SELECT * FROM %i WHERE account_id = %d', $this->table, $account ), ARRAY_A );
	}

	private function order_data( int $id ): array {
		$order = wc_get_order( $id );

		$data = $order->get_data();
		foreach ( [ 'line_items', 'tax_lines', 'shipping_lines', 'fee_lines', 'coupon_lines' ] as $type ) {
			$data[ $type ] = array_map( static function ( \WC_Order_Item $item ): array {
				return $item->get_data();
			}, $data[ $type ] );
		}

		return json_decode( wp_json_encode( $data ), true );
	}
}
