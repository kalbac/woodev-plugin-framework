<?php
/**
 * The stock of a marketplace without warehouses, and of a product without stock management.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Sync;

use Mockery;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;
use Woodev\Framework\Marketplace\Diagnostics\Why_Not_Syncing;
use Woodev\Framework\Marketplace\Links\Product_Link;
use Woodev\Framework\Marketplace\Sync\Mirror_Stock_Writer;
use Woodev\Framework\Marketplace\Sync\Stock_Flusher;
use Woodev\Framework\Marketplace\Sync\Stock_Intents;
use Woodev\Framework\Marketplace\Sync\Stock_Model;
use Woodev\Framework\Marketplace\Sync\Stock_Readback;
use Woodev\Framework\Marketplace\Sync\Unmanaged_Stock;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Stock_Pusher;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * `Capability::NO_WAREHOUSES` makes warehouse `0` the listing itself; `Unmanaged_Stock` makes a product without stock
 * management a stock source.
 *
 * @covers \Woodev\Framework\Marketplace\Sync\Stock_Model
 */
final class StockNoWarehouseTest extends Sync_Test_Case {
	/**
	 * The model of the marketplace under test.
	 *
	 * @var Stock_Model
	 */
	private $model;

	/**
	 * Stock status of the unmanaged products, by id.
	 *
	 * @var array<int,bool>
	 */
	private $status = [];

	/**
	 * A marketplace without warehouses whose unmanaged products send ten.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->model = new Stock_Model( false, 10 );
	}

	public function test_an_adapter_declares_its_model(): void {
		$adapter = Mockery::mock( Marketplace_Adapter::class, Unmanaged_Stock::class );
		$adapter->shouldReceive( 'supports' )->with( Capability::NO_WAREHOUSES )->andReturn( true );
		$adapter->shouldReceive( 'default_unmanaged_quantity' )->andReturn( 25 );

		$model = Stock_Model::of( $adapter );

		$this->assertFalse( $model->has_warehouses() );
		$this->assertSame( 25, $model->unmanaged_number( $this->account_now() ) );

		$plain = Mockery::mock( Marketplace_Adapter::class );
		$plain->shouldReceive( 'supports' )->andReturn( false );

		$this->assertTrue( Stock_Model::of( $plain )->has_warehouses() );
		$this->assertFalse( Stock_Model::of( $plain )->sends_unmanaged() );
	}

	public function test_stock_goes_to_the_listing_whatever_warehouse_the_account_names(): void {
		$product = $this->stock_product( 'simple', 101, 10, [ 'warehouse_id' => 33 ] );
		$this->hook_stock();
		$this->set_stock( $product, 7 );

		$this->flush();

		$this->assertSame( [ [ Scripted_Stock_Pusher::PUSH, Stock_Model::LISTING, [ 'simple' => 7 ] ] ], $this->market->requests );
		$this->assertSame( [ 'stock' => 7 ], $this->stock_row( $product, Stock_Model::LISTING )['sent_payload'] );
		$this->assertNull( $this->stock_row( $product ), 'no pair of the named warehouse' );
	}

	public function test_a_trashed_product_sends_zero_to_the_listing_before_the_archive(): void {
		$product = $this->stock_product( 'simple', 101 );
		$this->hook_stock();

		$this->trash( $product );
		$result = $this->flush();

		$this->assertSame( 1, $result->archived );
		$this->assertSame(
			[
				[ Scripted_Stock_Pusher::PUSH, Stock_Model::LISTING, [ 'simple' => 0 ] ],
				[ Scripted_Stock_Pusher::ARCHIVE, Stock_Model::LISTING, [ 'simple' ] ],
			],
			$this->market->requests
		);
	}

	public function test_the_reconcile_reads_the_listing_and_finds_drift(): void {
		$product = $this->stock_product( 'simple', 101, 8 );
		$this->hook_stock();
		$this->set_stock( $product, 8 );
		$this->flush();
		$this->market->present['simple'] = 5;
		$this->market->requests          = [];

		$changed = $this->reconcile();

		$this->assertSame( [ Scripted_Stock_Pusher::READ, Stock_Model::LISTING, [ 'simple' ] ], $this->market->requests[0] );
		$this->assertSame( 8, $changed[ $this->link_id( $product ) ]['expected'] );
		$this->assertSame( 5, $changed[ $this->link_id( $product ) ]['present'] );
	}

	public function test_an_unmanaged_product_in_stock_sends_the_number_and_zero_when_out(): void {
		$product = $this->unmanaged_product( 'service', 101, true );
		$hook    = $this->hook_stock();

		$hook->on_stock_status_change( $product, 'instock', $this->products[ $product ] );
		$this->flush();
		$this->assertSame( [ 'stock' => 10 ], $this->stock_row( $product, Stock_Model::LISTING )['sent_payload'] );

		$this->status[ $product ] = false;
		$hook->on_stock_status_change( $product, 'outofstock', $this->products[ $product ] );
		$this->flush();
		$this->assertSame( [ 'stock' => 0 ], $this->stock_row( $product, Stock_Model::LISTING )['sent_payload'] );
	}

	public function test_the_accounts_own_number_wins_over_the_adapters(): void {
		$this->set_account( [ Stock_Model::UNMANAGED_SETTING => 3 ] );
		$product = $this->unmanaged_product( 'service', 101, true );

		$this->hook_stock()->record_stock( $this->link_of( $product ) );

		$this->assertSame( [ 'stock' => 3 ], $this->intents()->pending_of( $this->account_id, $this->link_id( $product ), Stock_Model::LISTING, 'stock' )['payload'] );
	}

	public function test_the_reconcile_expects_the_number_of_an_unmanaged_product(): void {
		$product = $this->unmanaged_product( 'service', 101, true );
		$this->hook_stock()->record_stock( $this->link_of( $product ) );
		$this->flush();
		$this->market->present['service'] = 4;

		$changed = $this->reconcile();

		$this->assertSame( 10, $changed[ $this->link_id( $product ) ]['expected'] );
	}

	public function test_an_unmanaged_product_is_never_mirrored_into_the_shop(): void {
		$product = $this->unmanaged_product( 'service', 101, true );
		$this->set_account( [ 'stock_mode' => Wpdb_Account_Store::STOCK_MARKETPLACE ] );
		$this->market->present['service'] = 4;

		$this->assertSame( [], $this->reconcile() );
		$this->assertSame( 0, $this->wc_stock( $product ), 'the marketplace\'s four is not written' );
	}

	public function test_the_status_hooks_are_taken_only_where_unmanaged_products_send(): void {
		$hooks       = [ 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status' ];
		$this->model = new Stock_Model();
		$silent      = $this->hook_stock();
		$silent->register();

		foreach ( $hooks as $hook ) {
			$this->assertFalse( has_action( $hook, [ $silent, 'on_stock_status_change' ] ) );
		}

		$this->model = new Stock_Model( false, 10 );
		$sending     = $this->hook_stock();
		$sending->register();

		foreach ( $hooks as $hook ) {
			$this->assertSame( 10, has_action( $hook, [ $sending, 'on_stock_status_change' ] ) );
		}
	}

	public function test_a_marketplace_with_warehouses_and_no_seam_sends_nothing_for_an_unmanaged_product(): void {
		$this->model = new Stock_Model();
		$product     = $this->unmanaged_product( 'service', 101, true );

		$this->assertFalse( $this->hook_stock()->record_stock( $this->link_of( $product ) ) );
		$this->assertNull( $this->stock_row( $product ) );
	}

	public function test_no_warehouse_is_not_a_reason_without_warehouses(): void {
		$link    = new Product_Link( 1, 10, 0, 'SKU', [], Product_Link::STATE_CREATED, [ 'sync_stock' => true ] );
		$account = $this->account_now();
		$codes   = static function ( array $facts ) use ( $link, $account ): array {
			return array_map(
				static function ( Sync_Reason $reason ): string {
					return $reason->code();
				},
				Why_Not_Syncing::reasons( $link, $account, $facts )
			);
		};

		$this->assertContains( Sync_Reason::NO_WAREHOUSE, $codes( [] ) );
		$this->assertNotContains( Sync_Reason::NO_WAREHOUSE, $codes( [ 'has_warehouses' => false ] ) );
	}

	/**
	 * Hooks the recorder over the model under test.
	 *
	 * @return Stock_Intents
	 */
	protected function hook_stock(): Stock_Intents {
		$this->stock_hook = new Stock_Intents( [ $this->accounts(), 'get' ], $this->links(), $this->intents(), $this->queue(), $this->policy, $this->model );

		return $this->stock_hook;
	}

	/**
	 * Builds the flusher over the model under test.
	 *
	 * @return Stock_Flusher
	 */
	protected function flusher(): Stock_Flusher {
		return new Stock_Flusher( $this->queue(), $this->intents(), $this->links(), $this->market, $this->market, $this->limits(), $this->classifier, $this->pause(), null, $this->model );
	}

	/**
	 * Builds the readback over the model under test.
	 *
	 * @return Stock_Readback
	 */
	protected function readback(): Stock_Readback {
		return new Stock_Readback( $this->links(), $this->market, $this->intents(), $this->queue(), new Mirror_Stock_Writer(), $this->policy, null, null, $this->model );
	}

	/**
	 * Creates a linked product without stock management.
	 *
	 * @param string $offer     Article.
	 * @param int    $remote_id The marketplace's item id.
	 * @param bool   $in_stock  Stock status.
	 * @return int Product id.
	 */
	private function unmanaged_product( string $offer, int $remote_id, bool $in_stock ): int {
		$id = $this->stock_product( $offer, $remote_id, 0, [ 'manage_stock' => false ] );
		$this->status[ $id ] = $in_stock;
		$this->products[ $id ]->shouldReceive( 'is_in_stock' )->andReturnUsing(
			function () use ( $id ): bool {
				return $this->status[ $id ];
			}
		);

		return $id;
	}
}
