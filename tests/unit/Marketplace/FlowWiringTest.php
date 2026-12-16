<?php
/**
 * The wiring of the marketplace flows: everything hooked once, per plugin id, with the licence gate in front.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Secret_Cipher;
use Woodev\Framework\Marketplace\Admin\Order\Carrier_Actions;
use Woodev\Framework\Marketplace\Admin\Order\Carrier_Delivery_Entry;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Flow_Wiring;
use Woodev\Framework\Marketplace\Flows\Card_Importer;
use Woodev\Framework\Marketplace\Flows\Offer_Id_Renamer;
use Woodev\Framework\Marketplace\Flows\Wc_Order_Store;
use Woodev\Framework\Marketplace\Jobs\Card_Event_Handler;
use Woodev\Framework\Marketplace\Jobs\Event_Handler_Registry;
use Woodev\Framework\Marketplace\Jobs\Noop_Event_Handler;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Jobs\Posting_Jobs;
use Woodev\Framework\Marketplace\Sync\Stock_Intents;
use Woodev\Framework\Marketplace\Account\Account_Store;
use Woodev\Framework\Shipping\Admin\Orders\Orders_Registry;
use Woodev\Tests\Unit\Marketplace\Admin\Test_Marketplace_Plugin;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Action_Scheduler;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Price_Reader;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Push_Protocol;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Inbound_Decoder;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;
use Woodev\Tests\Unit\Marketplace\Support\Sqlite_Wpdb;
use Woodev\Tests\Unit\TestCase;

require_once __DIR__ . '/Admin/Test_Marketplace_Plugin.php';

/**
 * A plugin on the framework's own table store, which is what the wiring needs.
 */
final class Wired_Test_Plugin extends Test_Marketplace_Plugin {
	/** @var Wpdb_Account_Store|null */
	public $store;

	/** @return Account_Store */
	protected function get_account_store(): Account_Store {
		return $this->store ?? parent::get_account_store();
	}

	/** @var callable|null */
	public $write_gate;

	/** @return callable|null */
	protected function account_write_gate(): ?callable {
		return $this->write_gate;
	}
}

/**
 * @covers \Woodev\Framework\Marketplace\Flow_Wiring
 * @covers \Woodev\Framework\Marketplace\Marketplace_Plugin::register_marketplace_flows
 */
final class FlowWiringTest extends TestCase {

	private const PLUGIN = 'fake-seller';
	private const OTHER  = 'other-seller';

	/**
	 * Hooks one registration adds, with how many callbacks each gets. `poll_task` is shared by design: the export poll, the price
	 * poll and the label poll each answer their own kind of task.
	 *
	 * @var array<string,int>
	 */
	private const ACTIONS = [
		'woodev_%s_flush_sync'                    => 1,
		'woodev_%s_reconcile_stock'               => 1,
		'woodev_%s_reseed_stock'                  => 1,
		'woodev_%s_retry_stock'                   => 1,
		'woodev_%s_account_warehouse_changed'     => 1,
		'woodev_%s_recompute_prices'              => 1,
		'woodev_%s_refresh_prices'                => 1,
		'woodev_%s_export_batch'                  => 1,
		'woodev_%s_poll_task'                     => 3,
		'woodev_%s_link_cards'                    => 1,
		'woodev_%s_import_cards'                  => 1,
		'woodev_%s_refresh_cards'                 => 1,
		'woodev_%s_refresh_card_rows'             => 1,
		'woodev_%s_refresh_cards_daily'           => 1,
		'woodev_%s_refresh_catalog'               => 1,
		'woodev_%s_refresh_posting'               => 1,
		'woodev_%s_poll_postings'                 => 1,
		'woodev_%s_prune_labels'                  => 1,
		'woodev_%s_drain_events'                  => 1,
		'woodev_%s_drain_events_sweep'            => 1,
		'admin_post_woodev_%s_label'              => 1,
		'admin_post_nopriv_woodev_%s_label'       => 1,
		'woocommerce_product_set_stock'           => 1,
		'woocommerce_variation_set_stock'         => 1,
		'wp_trash_post'                           => 1,
		'before_delete_post'                      => 2,
		'untrashed_post'                          => 1,
		'woocommerce_product_object_updated_props' => 1,
		'rest_api_init'                           => 1,
	];

	/**
	 * Database.
	 *
	 * @var Sqlite_Wpdb
	 */
	private $db;

	/**
	 * Licence answer.
	 *
	 * @var bool
	 */
	private $licensed = true;

	/**
	 * Lines logged.
	 *
	 * @var string[]
	 */
	private $log = [];

	/**
	 * Fake Action Scheduler.
	 *
	 * @var Fake_Action_Scheduler
	 */
	private $scheduler;

	protected function setUp(): void {
		parent::setUp();

		Flow_Wiring::forget();
		Orders_Registry::instance()->reset_for_tests();

		// The wiring also hooks the orders-list filter, which is wp-admin only.
		Functions\when( 'is_admin' )->justReturn( false );

		$this->licensed  = true;
		$this->log       = [];
		$this->db        = new Sqlite_Wpdb();
		$this->scheduler = Fake_Action_Scheduler::install();

		foreach ( ( new Schema( 'fake_wildberries' ) )->statements( 'wp_', '' ) as $statement ) {
			$this->db->define( Sqlite_Tables::to_sqlite( $statement ) );
		}
	}

	protected function tearDown(): void {
		Orders_Registry::instance()->reset_for_tests();

		parent::tearDown();
	}

	/**
	 * A marketplace that offers everything: push, labels, exporting, a price reader.
	 *
	 * @param array<string,mixed> $policies Answers that replace the fake's.
	 * @return Fake_Marketplace_Adapter
	 */
	private function adapter( array $policies = [] ): Fake_Marketplace_Adapter {
		return new Fake_Marketplace_Adapter(
			null,
			array_merge(
				[
					'capabilities'    => [ Capability::IMPORT_PRODUCTS, Capability::GET_LABEL, Capability::PUSH_NOTIFICATIONS ],
					'inbound_decoder' => new Scripted_Inbound_Decoder(),
					'push_protocol'   => new Fake_Push_Protocol(),
					'price_reader'    => new Fake_Price_Reader(),
				],
				$policies
			)
		);
	}

	private function wiring( string $plugin_id, ?Marketplace_Adapter $adapter = null, ?callable $write_gate = null ): Flow_Wiring {
		$adapter  = $adapter ?? $this->adapter();
		$accounts = Wpdb_Account_Store::for_adapter( $this->db, ( new Schema( $adapter->id() ) )->table_name( 'accounts', 'wp_' ), new Secret_Cipher( 'test-salt' ), $adapter );

		return new Flow_Wiring(
			$plugin_id,
			$adapter,
			$accounts,
			$this->db,
			'wp_',
			new License_Gate(
				function (): bool {
					return $this->licensed;
				}
			),
			function ( string $line ): void {
				$this->log[] = $line;
			},
			static function (): void {},
			$write_gate
		);
	}

	/**
	 * Expects every hook of the table above to be added as often as it says, for one plugin id.
	 *
	 * @param string $plugin_id Plugin id in snake case, as the hooks are named.
	 */
	private function expect_every_hook_once( string $plugin_id ): void {
		foreach ( self::ACTIONS as $hook => $times ) {
			if ( 0 === $times ) {
				continue;
			}

			$name = false === strpos( $hook, '%s' ) ? $hook : sprintf( $hook, $plugin_id );

			Actions\expectAdded( $name )->times( $times );
		}

		// The schedule checks: stock and price sender, daily stock reconcile, posting poll, label prune, price task sweep, export sweep (the
		// same recurring action as the price one), weekly catalogue refresh, daily cards list refresh.
		Actions\expectAdded( 'action_scheduler_init' )->times( 8 );
		// A changed price rule is named after the adapter, not the plugin.
		Actions\expectAdded( 'woodev_fake_wildberries_profile_price_changed' )->once();
		// The settings screen fires this one after saving an account's markup or price direction.
		Actions\expectAdded( sprintf( 'woodev_%s_account_price_rules_changed', $plugin_id ) )->once();
		Filters\expectAdded( 'rest_pre_dispatch' )->once();
	}

	public function test_api_push_does_not_opt_in_to_file_publication(): void {
		Actions\expectAdded( 'woodev_fake_seller_feed_build' )->never();
		Actions\expectAdded( 'woodev_fake_seller_feed_refresh' )->never();
		Actions\expectAdded( 'woodev_fake_seller_feed_daily' )->never();
		Filters\expectAdded( 'rest_pre_serve_request' )->never();
		Functions\expect( 'register_rest_route' )->never();

		$adapter = $this->adapter( [ 'inbound_decoder' => null, 'push_protocol' => null, 'capabilities' => [ Capability::IMPORT_PRODUCTS ] ] );
		$this->assertTrue( $this->wiring( self::PLUGIN, $adapter )->register() );
		$this->assertNotContains( 'feed_items', ( new Schema( $adapter->id() ) )->table_keys() );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_feed_build' ) );
	}

	public function test_a_changed_account_price_rule_queues_a_recompute_for_that_account(): void {
		$listener = null;

		Actions\expectAdded( 'woodev_fake_seller_account_price_rules_changed' )->once()->whenHappen(
			static function ( $callback ) use ( &$listener ): void {
				$listener = $callback;
			}
		);

		$this->wiring( self::PLUGIN )->register();

		$this->assertIsCallable( $listener );
		$this->assertSame( [], $this->scheduler->of( 'woodev_fake_seller_recompute_prices' ), 'nothing is queued before the rule changes' );

		$listener( 7 );

		$queued = $this->scheduler->of( 'woodev_fake_seller_recompute_prices' );

		$this->assertCount( 1, $queued, 'the account price rule change queues one recompute job' );
		$this->assertSame( [ 7, 0 ], $queued[0]['args'] ?? null, 'it works the changed account from the first link' );
	}

	public function test_the_stock_sender_listens_for_the_cancelled_units_of_its_marketplace(): void {
		$listener = null;

		Actions\expectAdded( Wc_Order_Store::units_cancelled_hook( 'fake-seller' ) )->once()->whenHappen(
			static function ( $callback ) use ( &$listener ): void {
				$listener = $callback;
			}
		);

		$this->wiring( self::PLUGIN )->register();

		$this->assertInstanceOf( Stock_Intents::class, $listener[0] );
		$this->assertSame( 'on_units_cancelled', $listener[1] );
	}

	public function test_a_marketplace_that_names_carrier_actions_offers_its_delivery_and_listens_to_the_shipments(): void {
		Actions\expectAdded( 'woodev_shipping_order_exported' )->once();
		Actions\expectAdded( 'woodev_shipping_delivery_status_changed' )->once();
		Actions\expectAdded( 'woodev_fake_seller_carrier_action' )->once();

		$adapter = \Mockery::mock( Marketplace_Adapter::class, Carrier_Actions::class );

		foreach ( get_class_methods( Marketplace_Adapter::class ) as $method ) {
			$adapter->shouldReceive( $method )->andReturnUsing(
				function ( ...$args ) use ( $method ) {
					return $this->adapter()->$method( ...$args );
				}
			);
		}

		$this->wiring( self::PLUGIN, $adapter )->register();

		$order = \Mockery::mock( '\WC_Order' );
		$order->shouldReceive( 'get_meta' )->andReturn( 'yes' );
		$order->shouldReceive( 'get_created_via' )->andReturn( 'fake-seller' );
		$adapter->shouldReceive( 'carrier_actions' )->andReturn( [ Carrier_Actions::HANDED_OVER => 'deliver' ] );

		$this->assertInstanceOf( Carrier_Delivery_Entry::class, Orders_Registry::instance()->get_delivery_entry( $order ) );
	}

	public function test_a_marketplace_without_carrier_actions_offers_no_delivery(): void {
		Actions\expectAdded( 'woodev_shipping_order_exported' )->never();

		$this->wiring( self::PLUGIN )->register();

		$this->assertNull( Orders_Registry::instance()->get_delivery_entry( \Mockery::mock( '\WC_Order' ) ) );
	}

	public function test_every_flow_is_hooked_exactly_once(): void {
		$this->expect_every_hook_once( 'fake_seller' );

		$this->assertTrue( $this->wiring( self::PLUGIN )->register() );
	}

	public function test_a_second_call_adds_no_hook_no_schedule_and_no_route(): void {
		$this->expect_every_hook_once( 'fake_seller' );

		$wiring = $this->wiring( self::PLUGIN );

		$this->assertTrue( $wiring->register() );
		$this->assertFalse( $wiring->register(), 'the same object, again' );
		$this->assertFalse( $this->wiring( self::PLUGIN )->register(), 'another object of the same plugin id' );
		$this->assertSame( [], $this->scheduler->actions, 'registering creates no schedule: the runners do that on action_scheduler_init' );
	}

	public function test_two_plugins_on_one_framework_copy_share_no_hook_and_no_route(): void {
		$adapter_a = $this->adapter();

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once();
		Actions\expectAdded( 'woodev_other_seller_flush_sync' )->once();
		Actions\expectAdded( 'woodev_fake_seller_drain_events' )->once();
		Actions\expectAdded( 'woodev_other_seller_drain_events' )->once();
		Actions\expectAdded( 'woodev_fake_seller_poll_postings' )->once();
		Actions\expectAdded( 'woodev_other_seller_poll_postings' )->once();

		$this->assertTrue( $this->wiring( self::PLUGIN, $adapter_a )->register() );
		$this->assertTrue( $this->wiring( self::OTHER, $this->adapter() )->register() );
		$this->assertFalse( $this->wiring( self::OTHER, $this->adapter() )->register() );
	}

	public function test_ids_that_differ_only_in_dashes_and_underscores_are_one_plugin(): void {
		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once();

		$this->assertTrue( $this->wiring( 'fake-seller' )->register() );
		$this->assertFalse( $this->wiring( 'fake_seller' )->register(), 'same hooks, same group: not a second plugin' );
	}

	public function test_the_posting_poll_reads_the_option_of_the_unnormalised_plugin_id(): void {
		$this->assertSame( 'woodev_fake-seller_poll_postings_minutes', Posting_Jobs::option_key( self::PLUGIN ) );

		$this->expect_every_hook_once( 'fake_seller' );
		$this->wiring( self::PLUGIN )->register();
	}

	public function test_a_flow_the_adapter_cannot_serve_is_left_out(): void {
		$bare = $this->adapter(
			[
				'capabilities'    => [],
				'inbound_decoder' => null,
				'push_protocol'   => null,
				'price_reader'    => null,
				'label_provider'  => null,
				'posting_handler' => null,
			]
		);

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once();
		Actions\expectAdded( 'woodev_fake_seller_drain_events' )->never();
		Actions\expectAdded( 'woodev_fake_seller_export_batch' )->never();
		Actions\expectAdded( 'woodev_fake_seller_link_cards' )->never();
		Actions\expectAdded( 'woodev_fake_seller_import_cards' )->never();
		Actions\expectAdded( 'woodev_fake_seller_refresh_catalog' )->never();
		Actions\expectAdded( 'woodev_fake_seller_refresh_prices' )->never();
		Actions\expectAdded( 'woodev_fake_seller_poll_postings' )->never();
		Actions\expectAdded( 'woodev_fake_seller_prune_labels' )->never();
		Actions\expectAdded( 'rest_api_init' )->never();

		$this->assertTrue( $this->wiring( self::PLUGIN, $bare )->register() );
	}

	public function test_the_plugin_adds_its_event_handlers_before_the_drain_is_hooked(): void {
		$seen = null;

		Actions\expectDone( 'woodev_fake_seller_event_handlers' )->once()->whenHappen(
			static function ( $registry ) use ( &$seen ): void {
				$seen = $registry;
			}
		);

		$this->wiring( self::PLUGIN )->register();

		$this->assertInstanceOf( Event_Handler_Registry::class, $seen );
	}

	public function test_the_card_handler_is_registered_for_the_importers_event_types_before_the_plugin_filter_runs(): void {
		$seen = null;

		Actions\expectDone( 'woodev_fake_seller_event_handlers' )->once()->whenHappen(
			static function ( $registry ) use ( &$seen ): void {
				$seen = $registry;
			}
		);

		$this->wiring( self::PLUGIN )->register();

		$this->assertInstanceOf( Card_Event_Handler::class, $seen->for_type( 'CARD_CHANGED' ), 'the plugin finds the framework handler in place and may replace it' );
		$this->assertInstanceOf( Noop_Event_Handler::class, $seen->for_type( 'ORDER_CHANGED' ), 'and no other type got it' );
	}

	public function test_a_resolver_that_reads_single_cards_wraps_its_card_event_types_so_the_list_follows_them(): void {
		$seen = null;

		Actions\expectDone( 'woodev_fake_seller_event_handlers' )->once()->whenHappen(
			static function ( $registry ) use ( &$seen ): void {
				$seen = $registry;
			}
		);

		$this->wiring( self::PLUGIN, $this->adapter( [ 'link_resolver' => new \Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Paged_Link_Resolver() ] ) )->register();

		$this->assertInstanceOf( \Woodev\Framework\Marketplace\Jobs\Card_List_Event_Handler::class, $seen->for_type( 'card_changed' ), 'the list part names its own types' );
		$this->assertInstanceOf( Card_Event_Handler::class, $seen->for_type( 'CARD_CHANGED' ), 'the importer\'s type keeps its handler' );
	}

	/**
	 * An adapter that claims the capability but does not implement {@see Card_Importer}: the registry, the hooks and the job stay as
	 * they were.
	 *
	 * @return Marketplace_Adapter
	 */
	private function adapter_that_claims_import_but_is_not_an_importer(): Marketplace_Adapter {
		$fake   = $this->adapter();
		$mirror = \Mockery::mock( Marketplace_Adapter::class );

		foreach ( get_class_methods( Marketplace_Adapter::class ) as $method ) {
			$mirror->shouldReceive( $method )->andReturnUsing( [ $fake, $method ] );
		}

		return $mirror;
	}

	public function test_an_adapter_that_is_not_a_card_importer_gets_no_job_and_no_handler(): void {
		$adapter = $this->adapter_that_claims_import_but_is_not_an_importer();
		$seen    = null;

		$this->assertTrue( $adapter->supports( Capability::IMPORT_PRODUCTS ), 'it claims the capability' );
		$this->assertNotInstanceOf( Card_Importer::class, $adapter );

		Actions\expectAdded( 'woodev_fake_seller_import_cards' )->never();
		Actions\expectDone( 'woodev_fake_seller_event_handlers' )->once()->whenHappen(
			static function ( $registry ) use ( &$seen ): void {
				$seen = $registry;
			}
		);

		$this->assertTrue( $this->wiring( self::PLUGIN, $adapter )->register() );
		$this->assertInstanceOf( Noop_Event_Handler::class, $seen->for_type( 'CARD_CHANGED' ) );
	}

	public function test_an_importer_without_the_capability_gets_no_job_and_no_handler(): void {
		$seen = null;

		Actions\expectAdded( 'woodev_fake_seller_import_cards' )->never();
		Actions\expectDone( 'woodev_fake_seller_event_handlers' )->once()->whenHappen(
			static function ( $registry ) use ( &$seen ): void {
				$seen = $registry;
			}
		);

		$this->assertTrue( $this->wiring( self::PLUGIN, $this->adapter( [ 'capabilities' => [ Capability::PUSH_NOTIFICATIONS ] ] ) )->register() );
		$this->assertInstanceOf( Noop_Event_Handler::class, $seen->for_type( 'CARD_CHANGED' ) );
	}

	/**
	 * An adapter that is an {@see Offer_Id_Renamer} and reports the capability (or does not).
	 *
	 * @param string[] $capabilities What it reports.
	 * @return Marketplace_Adapter
	 */
	private function renaming_adapter( array $capabilities ): Marketplace_Adapter {
		$fake   = $this->adapter( [ 'capabilities' => $capabilities ] );
		$mirror = \Mockery::mock( Marketplace_Adapter::class, Offer_Id_Renamer::class );

		foreach ( get_class_methods( Marketplace_Adapter::class ) as $method ) {
			$mirror->shouldReceive( $method )->andReturnUsing( [ $fake, $method ] );
		}

		$mirror->shouldReceive( 'max_renames_per_request' )->andReturn( 25 );

		return $mirror;
	}

	public function test_the_article_change_job_is_hooked_only_for_a_renaming_adapter_that_reports_the_capability(): void {
		Actions\expectAdded( 'woodev_fake_seller_rename_offer_ids' )->once();

		$this->assertTrue( $this->wiring( self::PLUGIN, $this->renaming_adapter( [ Capability::RENAME_SKU ] ) )->register() );
	}

	public function test_an_adapter_that_claims_the_capability_without_the_contract_gets_no_article_change_job(): void {
		Actions\expectAdded( 'woodev_fake_seller_rename_offer_ids' )->never();

		$adapter = $this->adapter( [ 'capabilities' => [ Capability::RENAME_SKU ] ] );

		$this->assertTrue( $adapter->supports( Capability::RENAME_SKU ), 'it claims the capability' );
		$this->assertNotInstanceOf( Offer_Id_Renamer::class, $adapter );
		$this->assertTrue( $this->wiring( self::PLUGIN, $adapter )->register() );
	}

	public function test_a_renaming_adapter_without_the_capability_gets_no_article_change_job(): void {
		Actions\expectAdded( 'woodev_fake_seller_rename_offer_ids' )->never();

		$this->assertTrue( $this->wiring( self::PLUGIN, $this->renaming_adapter( [] ) )->register() );
	}

	public function test_the_import_job_does_not_need_push(): void {
		Actions\expectAdded( 'woodev_fake_seller_import_cards' )->once();
		Actions\expectAdded( 'woodev_fake_seller_drain_events' )->never();

		$this->assertTrue( $this->wiring( self::PLUGIN, $this->adapter( [ 'capabilities' => [ Capability::IMPORT_PRODUCTS ], 'inbound_decoder' => null, 'push_protocol' => null ] ) )->register() );
	}

	public function test_registering_makes_no_remote_call_and_reads_no_table(): void {
		$this->wiring( self::PLUGIN )->register();

		$this->assertSame( [], $this->db->statements, 'no query' );
		$this->assertSame( [], $this->scheduler->actions, 'nothing scheduled' );
		$this->assertSame( [], $this->log );
	}

	public function test_a_wired_sender_asks_the_licence_before_it_claims_the_account(): void {
		$flush = null;

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once()->whenHappen(
			static function ( $callback ) use ( &$flush ): void {
				$flush = $callback;
			}
		);

		$this->wiring( self::PLUGIN )->register();

		$adapter    = $this->adapter();
		$accounts   = Wpdb_Account_Store::for_adapter( $this->db, ( new Schema( 'fake_wildberries' ) )->table_name( 'accounts', 'wp_' ), new Secret_Cipher( 'test-salt' ), $adapter );
		$account_id = $accounts->save( new Account( 0, 'fake_wildberries', 'Основной', true, [ 'cabinet' => '4417', 'token' => 'tok-1' ] ) );

		$this->assertIsCallable( $flush );

		$this->licensed = false;
		$this->db->statements = [];
		$flush( $account_id );

		$this->assertSame( [], $this->claims(), 'the lapsed licence ends the run before the account row is claimed' );

		$this->licensed = true;
		$flush( $account_id );

		$this->assertNotSame( [], $this->claims(), 'with the licence in force the same run takes the claim' );
	}

	/**
	 * The statements that touch the account row's claim.
	 *
	 * @return string[]
	 */
	private function claims(): array {
		return array_values(
			array_filter(
				$this->db->statements,
				static function ( string $statement ): bool {
					return false !== stripos( $statement, 'claim_token' ) && 0 === stripos( ltrim( $statement ), 'UPDATE' );
				}
			)
		);
	}

	public function test_a_write_gate_that_refuses_an_account_stops_its_flush_before_the_claim(): void {
		$flush = null;
		$allow = false;
		$asked = [];

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once()->whenHappen(
			static function ( $callback ) use ( &$flush ): void {
				$flush = $callback;
			}
		);

		$this->wiring(
			self::PLUGIN,
			null,
			function ( Account $account ) use ( &$allow, &$asked ): bool {
				$asked[] = $account->id();

				return $allow;
			}
		)->register();

		$adapter    = $this->adapter();
		$accounts   = Wpdb_Account_Store::for_adapter( $this->db, ( new Schema( 'fake_wildberries' ) )->table_name( 'accounts', 'wp_' ), new Secret_Cipher( 'test-salt' ), $adapter );
		$account_id = $accounts->save( new Account( 0, 'fake_wildberries', 'Основной', true, [ 'cabinet' => '4417', 'token' => 'tok-1' ] ) );

		$this->assertIsCallable( $flush );

		$this->db->statements = [];
		$flush( $account_id );

		$this->assertContains( $account_id, $asked, 'the flush asks the write gate about the account' );
		$this->assertSame( [], $this->claims(), 'a refused account is not claimed, so nothing is sent' );

		$allow = true;
		$flush( $account_id );

		$this->assertNotSame( [], $this->claims(), 'once the gate lets the account write, the same run takes the claim' );
	}

	public function test_the_plugins_write_gate_reaches_the_flush_job_gate(): void {
		global $wpdb;

		$wpdb   = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A test double of WordPress's database.
		$plugin = new Wired_Test_Plugin( self::PLUGIN, [ 'id' => 'fake-seller', 'title' => 'Fake', 'icon' => '', 'position' => '56' ] );
		$plugin->store = Wpdb_Account_Store::for_adapter( $this->db, ( new Schema( 'fake_wildberries' ) )->table_name( 'accounts', 'wp_' ), new Secret_Cipher( 'test-salt' ), $plugin->get_marketplace_adapter() );
		$plugin->write_gate = static function (): bool {
			return false;
		};

		$flush = null;

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once()->whenHappen(
			static function ( $callback ) use ( &$flush ): void {
				$flush = $callback;
			}
		);

		$plugin->register_marketplace_flows();

		$account_id = $plugin->store->save( new Account( 0, 'fake_wildberries', 'Основной', true, [ 'cabinet' => '4417', 'token' => 'tok-1' ] ) );

		$this->assertIsCallable( $flush );

		$this->db->statements = [];
		$flush( $account_id );

		$this->assertSame( [], $this->claims(), 'the plugin\'s refusing write gate reaches the flush: no claim, nothing sent' );
	}

	public function test_the_plugin_wires_its_flows_once_however_often_it_is_asked(): void {
		global $wpdb;

		$wpdb   = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A test double of WordPress's database.
		$plugin = new Wired_Test_Plugin( self::PLUGIN, [ 'id' => 'fake-seller', 'title' => 'Fake', 'icon' => '', 'position' => '56' ] );
		$plugin->store = Wpdb_Account_Store::for_adapter( $this->db, ( new Schema( 'fake_wildberries' ) )->table_name( 'accounts', 'wp_' ), new Secret_Cipher( 'test-salt' ), $plugin->get_marketplace_adapter() );

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->once();

		$plugin->register_marketplace_flows();
		$plugin->register_marketplace_flows();
	}

	public function test_a_plugin_with_another_kind_of_account_store_runs_no_flow(): void {
		$plugin = new Test_Marketplace_Plugin( self::PLUGIN, [ 'id' => 'fake-seller', 'title' => 'Fake', 'icon' => '', 'position' => '56' ] );

		Actions\expectAdded( 'woodev_fake_seller_flush_sync' )->never();

		$plugin->register_marketplace_flows();
	}
}
