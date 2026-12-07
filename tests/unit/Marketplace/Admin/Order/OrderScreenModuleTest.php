<?php
/**
 * Unit tests for the wiring of the read-only order screen.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Order;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Marketplace\Account\Credential_Fields;
use Woodev\Framework\Marketplace\Account\Secret_Cipher;
use Woodev\Framework\Marketplace\Admin\Menu;
use Woodev\Framework\Marketplace\Admin\Order\Label_Button;
use Woodev\Framework\Marketplace\Admin\Order\Order_Screen_Module;
use Woodev\Framework\Marketplace\Admin\Page;
use Woodev\Framework\Marketplace\Admin\Shared\Label_Availability;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Action_Gate;
use Woodev\Framework\Marketplace\Admin\Order\Seller_Actions;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Label_Store;
use Woodev\Framework\Marketplace\Marketplace_Plugin;
use Woodev\Framework\Marketplace\Orders\Order_Registry;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Label_Provider;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Order_Meta;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Settings_Descriptor;
use Woodev\Tests\Unit\Marketplace\Support\Sqlite_Wpdb;
use Woodev\Tests\Unit\TestCase;

/**
 * Every marketplace plugin gets the read-only order screen, whatever else its adapter offers, and only in the admin, once.
 */
final class OrderScreenModuleTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();

		Order_Screen_Module::forget();
		Functions\when( 'is_admin' )->justReturn( true );
	}

	public function test_an_adapter_with_no_optional_capability_still_gets_the_screen(): void {
		Actions\expectAdded( 'add_meta_boxes' )->once();
		Actions\expectAdded( 'woocommerce_process_shop_order_meta' )->twice(); // The savers are unhooked, then the delivery is saved.
		Filters\expectAdded( 'wc_order_is_editable' )->once();

		Order_Screen_Module::register( $this->plugin(), new Sqlite_Wpdb() );
	}

	public function test_outside_the_admin_nothing_is_hooked(): void {
		Functions\when( 'is_admin' )->justReturn( false );

		Actions\expectAdded( 'add_meta_boxes' )->never();
		Filters\expectAdded( 'wc_order_is_editable' )->never();

		Order_Screen_Module::register( $this->plugin(), new Sqlite_Wpdb() );
	}

	public function test_a_second_call_for_the_same_plugin_hooks_nothing_twice(): void {
		Actions\expectAdded( 'add_meta_boxes' )->once();

		$plugin = $this->plugin();

		Order_Screen_Module::register( $plugin, new Sqlite_Wpdb() );
		Order_Screen_Module::register( $plugin, new Sqlite_Wpdb() );
	}

	public function test_an_adapter_with_seller_actions_gets_their_ajax(): void {
		Actions\expectAdded( 'wp_ajax_woodev_fake_seller_action' )->once();
		Actions\expectAdded( 'wp_ajax_woodev_fake_seller_options' )->once();

		$db       = new Sqlite_Wpdb();
		$accounts = new Wpdb_Account_Store( $db, 'wp_woodev_fake_accounts', new Secret_Cipher( 'test-salt' ), 'fake', new Credential_Fields( 'cabinet_ref', [ 'api_token' ] ) );

		Order_Screen_Module::register( $this->plugin( Seller_Actions::class ), $db, $accounts );
	}

	public function test_the_label_button_downloads_only_a_document_of_this_posting_alone(): void {
		Functions\when( 'rest_url' )->returnArg();
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'add_query_arg' )->justReturn( 'admin.php?page=wc-admin' );

		$db = new Sqlite_Wpdb();
		Sqlite_Tables::install( $db );
		$store  = new Wpdb_Label_Store( $db, Sqlite_Tables::table( 'tasks' ), Sqlite_Tables::table( 'documents' ) );
		$stored = $this->label_stored( $db );

		$store->add_document( 7, null, [ 'P-1', 'P-2' ], 'application/pdf', 'pdf' );
		$this->assertFalse( $stored( 7, 'P-1' ), 'A batch file is not the label of one of its orders: the button asks for a new one.' );

		$store->add_document( 7, null, [ 'P-1' ], 'application/pdf', 'pdf' );
		$store->add_document( 7, null, [ 'P-1', 'P-3' ], 'application/pdf', 'pdf' );
		$this->assertTrue( $stored( 7, 'P-1' ), 'The single label counts, also behind a newer batch.' );
		$this->assertFalse( $stored( 7, 'P-3' ) );
	}

	/**
	 * The module's own «is a label stored» answer of the order screen button.
	 *
	 * @param Sqlite_Wpdb $db Database with the fake marketplace's tables.
	 * @return callable `function ( int $account_id, string $external_key ): bool`.
	 */
	private function label_stored( Sqlite_Wpdb $db ): callable {
		$adapter = Mockery::mock( Marketplace_Adapter::class );
		$adapter->shouldReceive( 'id' )->andReturn( Sqlite_Tables::MARKETPLACE_ID );
		$adapter->shouldReceive( 'label_provider' )->andReturn( new Fake_Label_Provider() );
		$adapter->shouldReceive( 'supports' )->andReturn( true );

		$plugin = Mockery::mock( Marketplace_Plugin::class );
		$plugin->shouldReceive( 'get_marketplace_admin_menu' )->andReturn(
			new Menu( 'fake-seller', [ 'id' => 'fake-seller', 'title' => 'Fake' ], [ Page::from_array( [ 'slug' => 'orders', 'title' => 'Заказы', 'kind' => 'records', 'tables' => [ 'orders' ] ] ) ] )
		);
		$plugin->shouldReceive( 'get_id' )->andReturn( 'fake-seller' );
		$plugin->shouldReceive( 'get_version' )->andReturn( '1.0' );

		$build = new \ReflectionMethod( Order_Screen_Module::class, 'label_button' );
		if ( PHP_VERSION_ID < 80100 ) {
			$build->setAccessible( true );
		}
		$button = $build->invoke(
			null,
			$plugin,
			$adapter,
			new Order_Registry( $db, Sqlite_Tables::table( 'postings' ) ),
			'',
			new Posting_Action_Gate( new Label_Availability( null ) ),
			static function () {
				return null;
			},
			$db
		);
		$this->assertInstanceOf( Label_Button::class, $button );

		$property = new \ReflectionProperty( Label_Button::class, 'label_stored' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}

		return $property->getValue( $button );
	}

	/**
	 * Builds a plugin over an adapter that offers nothing optional, or one more contract.
	 *
	 * @param string ...$contracts Further contracts the adapter implements.
	 * @return Marketplace_Plugin
	 */
	private function plugin( string ...$contracts ): Marketplace_Plugin {
		$adapter = Mockery::mock( Marketplace_Adapter::class, ...$contracts );
		$adapter->shouldReceive( 'id' )->andReturn( 'fake' );
		$adapter->shouldReceive( 'settings_descriptor' )->andReturn( new Fake_Settings_Descriptor( new Credential_Fields( 'cabinet_ref', [ 'api_token' ] ) ) );
		$adapter->shouldReceive( 'order_meta' )->andReturn( new Fake_Order_Meta() );
		$adapter->shouldReceive( 'label_provider' )->andReturn( null );

		$plugin = Mockery::mock( Marketplace_Plugin::class );
		$plugin->shouldReceive( 'get_marketplace_adapter' )->andReturn( $adapter );
		$plugin->shouldReceive( 'get_id' )->andReturn( 'fake-seller' );
		$plugin->shouldReceive( 'get_version' )->andReturn( '1.0' );
		$plugin->shouldReceive( 'get_framework_assets_url' )->andReturn( 'https://example.test/woodev/assets' );

		return $plugin;
	}
}
