<?php
/**
 * Catalogue file publication with a fake marketplace and real WordPress, MariaDB and filesystem.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Admin\Records\Action_State_Exception;
use Woodev\Framework\Admin\Records\Records_Definition;
use Woodev\Framework\Admin\Records\Row_Normalizer;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Account\Secret_Cipher;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Run_Line;
use Woodev\Framework\Marketplace\Admin\Shared\Detach_Warning;
use Woodev\Framework\Marketplace\Admin\Shared\Detach_Warning_Text;
use Woodev\Framework\Marketplace\Admin\Guard\Admin_Guard;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Filter;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Ids;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Module;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Reader;
use Woodev\Framework\Marketplace\Admin\Product\Embedded_Screens;
use Woodev\Framework\Marketplace\Admin\Product\Product_Tab_Facts;
use Woodev\Framework\Marketplace\Admin\Product\Variation_Bulk_Actions;
use Woodev\Framework\Marketplace\Admin\Product\Screen_Names;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Catalog\Catalog_Schema;
use Woodev\Framework\Marketplace\Catalog\Conditional_Catalog_Schema;
use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Catalog\Field_Definition;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Catalog\Profile;
use Woodev\Framework\Marketplace\Catalog\Source;
use Woodev\Framework\Marketplace\Catalog\Validation_Context;
use Woodev\Framework\Marketplace\Catalog\Validation_Report;
use Woodev\Framework\Marketplace\Catalog\Validation_Rule;
use Woodev\Framework\Marketplace\Catalog\Rules\Selling_Price_Rule;
use Woodev\Framework\Marketplace\Catalog\Rules\Required_Fields_Rule;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Pinned_Offer_Id;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Uninstaller;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Catalog_Cache;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Mapping_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Profile_Store;
use Woodev\Framework\Marketplace\Deletion\Deletion_Module;
use Woodev\Framework\Marketplace\Feed\Feed_Admission;
use Woodev\Framework\Marketplace\Flows\Listing_Takeover;
use Woodev\Framework\Marketplace\Feed\Feed_Address;
use Woodev\Framework\Marketplace\Feed\Feed_Builder;
use Woodev\Framework\Marketplace\Feed\Feed_Document;
use Woodev\Framework\Marketplace\Feed\Feed_Item_Assets;
use Woodev\Framework\Marketplace\Feed\Local_Feed_Publication;
use Woodev\Framework\Marketplace\Jobs\Claim_Lost;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;
use Woodev\Framework\Marketplace\Feed\Feed_References;
use Woodev\Framework\Marketplace\Feed\Tracks_Feed_Exposure;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Gateway;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Admission;
use Woodev\Framework\Marketplace\Feed\Feed_Files;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Framework\Marketplace\Flow_Wiring;
use Woodev\Framework\Marketplace\Flows\Link_Detacher;
use Woodev\Framework\Marketplace\Flows\Export_Service;
use Woodev\Framework\Marketplace\Flows\Initial_Offer_Id_Source;
use Woodev\Framework\Marketplace\Governor\Sync_Cadence;
use Woodev\Framework\Marketplace\Jobs\Export_Not_Scheduled;
use Woodev\Framework\Marketplace\Jobs\Export_Scheduler;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Framework\Marketplace\Ledger\Wpdb_Task_Ledger;
use Woodev\Framework\Marketplace\Marketplace_Plugin;
use Woodev\Framework\Marketplace\Ledger\Item_Result;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Framework\Marketplace\Price\Price_Pair;
use Woodev\Framework\Marketplace\Price\Price_Pusher;
use Woodev\Framework\Marketplace\Price\Push_Receipt;
use Woodev\Framework\Marketplace\Stock\Sync_State_Store;
use Woodev\Framework\Marketplace\Sync\Price_Intents;
use Woodev\Framework\Marketplace\Sync\Sync_Limits;
use Woodev\Framework\Marketplace\Settings\Effective_Settings;
use Woodev\Framework\Marketplace\Settings\Accounts_Sections;
use Woodev\Framework\Marketplace\Settings\Account_Status;
use Woodev\Framework\Marketplace\Settings\Account_Catalog_Settings;
use Woodev\Framework\Marketplace\Settings\Listing_Text_Settings;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Fields;
use Woodev\Framework\Marketplace\Settings\Catalog_Value_Settings;
use Woodev\Framework\Marketplace\Settings\Extension_Field;
use Woodev\Framework\Marketplace\Settings\Settings_Module;
use Woodev\Framework\Marketplace\Settings\Warehouse_Options;
use Woodev\Framework\Marketplace\Stock\Sync_State_Queue;
use Woodev\Framework\Settings\Settings_Page_Registry;
use Woodev\Tests\Integration\TestCase;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Article_Lifecycle;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Export_Facts;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Article_Policy;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Listing_Descriptor;

// Feed_Address resolves this test-only SAPI double from the production namespace.
require_once __DIR__ . '/Feed_Connection_Fixture.php';

class FeedPublicationTest extends TestCase {
	private array $reconciliation_pushes = [];


	private string $directory;
	private Schema $schema;
	private Fake_File_Adapter $adapter;
	private Wpdb_Account_Store $accounts;
	private \WP_REST_Server $server;
	private bool $licensed = true;
	private bool $writes_allowed = true;
	private ?Marketplace_Plugin $local_plugin = null;
	private array $fixture_links = [];
	private array $flow_errors = [];

	protected function setUp(): void {
		global $wpdb, $wp_rest_server;

		$this->directory = sys_get_temp_dir() . '/framework-af1-test-' . bin2hex( random_bytes( 8 ) );
		$this->adapter   = 0 === strpos( $this->getName( false ), 'test_assets_' ) ? new Fake_Asset_Adapter() : new Fake_File_Adapter();
		if ( 'test_exposure_ignores_asset_gets_and_is_erased_with_the_account' === $this->getName( false ) ) {
			$this->adapter = new Fake_Exposure_Asset_Adapter();
		} elseif ( 0 === strpos( $this->getName( false ), 'test_exposure_' ) ) {
			$this->adapter = new Fake_Exposure_Adapter();
		}
		$facts = $this->getProvidedData()[0] ?? null;
		if ( $facts instanceof Initial_Article_Fixture ) {
			$this->adapter = new Fake_File_Adapter(
				null,
				[
					'capabilities'   => [ Capability::IMPORT_PRODUCTS, Capability::CEIL_PRICE_TO_UNIT ],
					'article_policy' => new Fake_Article_Policy( 100 ),
					'export_facts'   => $facts,
				]
			);
		}
		if ( 'test_destination_ceiling_reaches_the_feed_and_price_sender' === $this->getName( false ) ) {
			$pusher = $this->createMock( Price_Pusher::class );
			$pusher->expects( $this->once() )->method( 'submit' )->willReturnCallback(
				function ( Account $account, array $lines ): Push_Receipt {
					$this->assertCount( 1, $lines );
					$this->assertSame( '1482.00', $lines[0]->pair()->price()->to_string() );
					$link_id = $lines[0]->link()->link_id();
					return Push_Receipt::immediate( [ $link_id => Item_Result::success( $link_id ) ] );
				}
			);
			$this->adapter = new Fake_File_Adapter(
				null,
				[
					'capabilities' => [ Capability::IMPORT_PRODUCTS, Capability::CEIL_PRICE_TO_UNIT ],
					'price_pusher' => $pusher,
					'sync_limits'  => new Sync_Limits( 100, 100, 1.0 ),
				]
			);
		}
		if ( 0 === strpos( $this->getName( false ), 'test_price_reconciliation_' ) ) {
			$this->reconciliation_pushes = [];
			$pusher = $this->createMock( Price_Pusher::class );
			$pusher->method( 'submit' )->willReturnCallback(
				function ( Account $account, array $lines ): Push_Receipt {
					$this->assertCount( 1, $lines );
					$link_id = $lines[0]->link()->link_id();
					$this->reconciliation_pushes[] = [ $account->id(), $link_id, $lines[0]->pair()->price()->to_string() ];
					return Push_Receipt::immediate( [ $link_id => Item_Result::success( $link_id ) ] );
				}
			);
			$this->adapter = new Fake_Exposure_Adapter(
				null,
				[
					'capabilities'  => [ Capability::IMPORT_PRODUCTS, Capability::CEIL_PRICE_TO_UNIT ],
					'price_pusher'  => $pusher,
					'price_cadence' => new Sync_Cadence( 600, 4 ),
					'sync_limits'   => new Sync_Limits( 100, 100, 1.0 ),
				]
			);
		}
		if ( 0 === strpos( $this->getName( false ), 'test_local_feed_' ) ) {
			$this->adapter = new Fake_Local_Feed_Adapter();
		}
		if ( 0 === strpos( $this->getName( false ), 'test_local_feed_admission_' ) ) {
			$this->adapter = in_array( $this->getName( false ), [ 'test_local_feed_admission_takeover_notice', 'test_local_feed_admission_native_takeover' ], true )
				? new Fake_Listing_Takeover_Adapter() : new Fake_Feed_Admission_Adapter();
		}
		$this->schema    = new Schema( $this->adapter->id(), true );

		// Make real tables before WP_UnitTestCase starts its transaction.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( array_values( $this->schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() ) ) );
		parent::setUp();
		update_option( 'woocommerce_currency', 'RUB' );

		$directory = $this->directory;
		add_filter(
			'upload_dir',
			static function ( array $uploads ) use ( $directory ): array {
				$uploads['basedir'] = $directory;
				return $uploads;
			}
		);
		add_filter( 'woodev_feed_test_feed_build_pause', '__return_zero' );
		add_filter( 'woodev_marketplace_feed_refresh_pause', '__return_zero' );
		$this->accounts = Wpdb_Account_Store::for_adapter( $wpdb, $this->schema->table_name( 'accounts', $wpdb->prefix ), new Secret_Cipher( 'feed-test-salt' ), $this->adapter );

		Flow_Wiring::forget();
		if ( $this->adapter instanceof Local_Feed_Publication ) {
			Embedded_Screens::forget();
			$this->register_local_plugin();
		} else {
			( new Flow_Wiring(
				'feed-test',
				$this->adapter,
				$this->accounts,
				$wpdb,
				$wpdb->prefix,
				new License_Gate( fn(): bool => $this->licensed ),
				function ( string $message ): void {
					$this->flow_errors[] = $message;
				},
				static function (): void {},
				fn(): bool => $this->writes_allowed
			) )->register();
		}

		$wp_rest_server = null;
		$this->server   = rest_get_server();
	}

	protected function tearDown(): void {
		global $wpdb, $wp_rest_server;

		$wp_rest_server = null;
		Flow_Wiring::forget();
		parent::tearDown();

		// Local completion commits the link transaction, so the test rollback may leave feed jobs behind.
		$pending = $this->adapter instanceof Local_Feed_Publication
			? as_get_scheduled_actions( [ 'group' => 'woodev-feed-test', 'status' => 'pending' ], 'ids' )
			: $this->export_actions();
		foreach ( $pending as $action ) {
			\ActionScheduler::store()->cancel_action( $action );
		}

		foreach ( $this->schema->table_names( $wpdb->prefix ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}

		if ( is_dir( $this->directory ) ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $files as $file ) {
				$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
			rmdir( $this->directory );
		}
	}

	/** @dataProvider mass_removal_cases */
	public function test_mass_removal_uses_active_rows_in_the_published_file( int $previous, int $next, bool $held, ?string $filter = null ): void {
		$account = $this->account( 'mass-removal' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $account, 1, $previous );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertNull( $gateway->feed_status( $account->id() )['hold'] );
		$before = $this->fetch( $account )[1];

		if ( null !== $filter ) {
			add_filter( 'woodev_marketplace_feed_hold_' . $filter, '__return_zero' );
		}
		$this->withdraw_fixture_items( $account, $next + 1 );
		$this->assertSame( 'complete', $this->build( $account ) );
		$hold = $gateway->feed_status( $account->id() )['hold'];
		if ( $held ) {
			$this->assertSame( $previous, $hold['previous_count'] );
			$this->assertSame( $next, $hold['candidate_count'] );
			$this->assertSame( $previous - $next, $hold['removed'] );
			$this->assertSame( $before, $this->fetch( $account )[1] );
			$this->assertLessThan( 0, $this->closed_at( $account, 'offer-' . $previous ) );
			$this->assertSame( [], $this->pending( $account, true ) );
			$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
			$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		}
		$this->assertNull( $gateway->feed_status( $account->id() )['hold'] );
		$this->assertSame( $next, $this->files( $account )->published_active_count() );
		$after = $this->fetch( $account )[1];
		$this->assertSame( $next, substr_count( $after, '<item ' ) );
		$this->assertSame( $previous - $next, substr_count( $after, '<DateEnd>' ) );
		$this->assertGreaterThan( 0, $this->closed_at( $account, 'offer-' . $previous ) );
	}

	public static function mass_removal_cases(): array {
		return [
			'large drop' => [ 100, 10, true ],
			'over half' => [ 40, 19, true ],
			'exactly half' => [ 40, 20, false ],
			'below minimum' => [ 19, 0, false ],
			'fraction filter' => [ 40, 20, true, 'removed_fraction' ],
			'minimum filter' => [ 19, 0, true, 'min_removed' ],
		];
	}

	public function test_mass_removal_legacy_publication_starts_with_an_unknown_baseline(): void {
		$account = $this->account( 'legacy-count' );
		$this->submit( $account, 1, 100 );
		$this->build( $account );
		$this->files( $account )->write( 'legacy-counts.json', [] );
		$this->withdraw_fixture_items( $account, 11 );
		$this->build( $account );

		$this->assertNull( $this->adapter->export_gateway()->feed_status( $account->id() )['hold'] );
		$this->assertSame( 10, $this->files( $account )->published_active_count() );
		$this->assertSame( 90, substr_count( $this->fetch( $account )[1], '<DateEnd>' ) );
	}

	public function test_mass_removal_ignores_closed_rows_in_the_published_baseline(): void {
		$account = $this->account( 'published-closures' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $account, 1, 40 );
		$this->build( $account );
		$this->withdraw_fixture_items( $account, 21 );
		$this->build( $account );
		$this->assertSame( 20, substr_count( $this->fetch( $account )[1], '<DateEnd>' ) );

		$this->withdraw_fixture_items( $account, 1, 20 );
		$this->build( $account );
		$hold = $gateway->feed_status( $account->id() )['hold'];
		$this->assertSame( 20, $hold['previous_count'] );
		$this->assertSame( 0, $hold['candidate_count'] );
		$this->assertSame( 20, $hold['removed'] );
		$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		$this->assertSame( 40, substr_count( $this->fetch( $account )[1], '<DateEnd>' ) );
	}

	public function test_exposure_held_generation_rejects_replaced_and_cross_account_confirmations(): void {
		$account = $this->account( 'held-generation' );
		$other   = $this->account( 'other' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $other, 1, 1 );
		$this->build( $other );
		$this->submit( $account, 1, 100, 'original' );
		$this->build( $account );
		$files = $this->files( $account );
		$published = $files->publication();
		$this->withdraw_fixture_items( $account, 11 );
		$this->build( $account );
		$first = $gateway->feed_status( $account->id() )['hold']['candidate_id'];
		$this->assertSame( $published, $files->publication() );
		$this->assertFalse( $gateway->confirm_held_feed( $other->id(), $first ) );

		$this->submit( $account, 1, 1, 'replacement' );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $first ) );
		$this->build( $account );
		$hold = $gateway->feed_status( $account->id() )['hold'];
		$this->assertNotSame( $first, $hold['candidate_id'] );
		$this->assertSame( 100, $hold['previous_count'] );
		$this->assertSame( 10, $hold['candidate_count'] );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $first ) );
		$this->assertStringNotContainsString( 'replacement', $this->fetch( $account )[1] );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );

		$this->licensed = false;
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		$this->licensed = true;
		$files->write( 'refresh.json', [ 'pending' => [ 'all' => [ true ] ] ] );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		$files->write( 'refresh.json', [] );

		// A pointer write failure keeps the held XML and its references available for the same confirmation.
		mkdir( $files->path( 'published.json.tmp' ) );
		try {
			$gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] );
			$this->fail( 'Expected a pointer write failure.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Cannot save the catalogue file state.', $error->getMessage() );
		} finally {
			rmdir( $files->path( 'published.json.tmp' ) );
		}
		$this->assertSame( $published, $files->publication() );
		$staged = $files->read( 'build.json' );
		$xml = $files->path( 'xml-' . $staged['generation'] );
		$this->assertFileExists( $xml );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( $staged, $files->read( 'build.json' ) );
		$this->assertFileExists( $xml );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertStringContainsString( 'replacement', $this->fetch( $account )[1] );
		$this->assertIsInt( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertSame( 1, $this->files( $other )->published_active_count() );
	}

	public function test_daily_preserves_a_held_candidate_and_schedules_other_accounts(): void {
		$account = $this->account( 'daily-hold' );
		$other = $this->account( 'daily-normal' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $other, 1, 1 );
		$this->build( $other );
		$this->submit( $account, 1, 40 );
		$this->build( $account );
		$published = $this->fetch( $account )[1];
		$this->withdraw_fixture_items( $account, 20 );
		$this->build( $account );
		$files = $this->files( $account );
		$state = $files->read( 'build.json' );
		$id = $state['hold']['candidate_id'];

		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertCount( 1, $this->pending( $other ) );
		$this->assertSame( 'complete', $this->build( $other ) );
		$this->assertSame( $state, $files->read( 'build.json' ) );
		$this->assertSame( [], $this->pending( $account ) );

		$this->licensed = false;
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $id ) );
		$this->licensed = true;
		$this->writes_allowed = false;
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $id ) );
		$this->writes_allowed = true;
		$this->assertTrue( $this->accounts->set_part_states_for_credentials( $account->id(), $account->credentials(), [ Part_State::refused( Account_Part::PUBLICATION, 'Fixture access denied' ) ] ) );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $id ) );
		$this->assertTrue( $this->accounts->set_part_states_for_credentials( $account->id(), $account->credentials(), [ Part_State::available( Account_Part::PUBLICATION ) ] ) );
		$this->accounts->set_enabled( $account->id(), false );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $id ) );
		$this->accounts->set_enabled( $account->id(), true );

		$this->assertSame( $state, $files->read( 'build.json' ) );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertSame( $published, $this->fetch( $account )[1] );
		$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $id ) );
	}

	private function withdraw_fixture_items( Account $account, int $first, ?int $last = null ): void {
		global $wpdb;
		$table = $this->schema->table_name( 'links', $wpdb->prefix );
		$length = null === $last ? null : $last - $first + 1;
		foreach ( array_slice( $this->fixture_links[ $account->id() ], $first - 1, $length ) as $link_id ) {
			$product_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT wc_product_id FROM %i WHERE link_id = %d', $table, $link_id ) );
			$this->assertSame( 1, $wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => $product_id ] ) );
			clean_post_cache( $product_id );
		}
		do_action( 'woodev_feed_test_feed_changed', $account->id() );
	}

	public function test_exposure_requires_a_complete_get_of_the_open_xml(): void {
		$account = $this->account( 'exposure' );
		$other   = $this->account( 'other' );
		$gateway = $this->adapter->export_gateway();

		$this->submit( $account, 1, 2 );
		$this->submit( $other, 1, 1 );
		$this->assertSame( 404, $this->fetch( $account )[0]->get_status() );
		$this->build( $account );
		$this->build( $other );
		$this->assertSame( 200, $this->fetch( $account, 'HEAD' )[0]->get_status() );
		$this->assertSame( 404, $this->fetch( $account, 'GET', str_repeat( '0', 64 ) )[0]->get_status() );

		[ $request, $response ] = $this->open_download( $account );
		$this->assertSame( '', $this->serve_download( $request, $response, true ) );
		$this->assertSame( '', $this->serve_download( $request, $response ) );

		[ $request, $response ] = $this->open_download( $account );
		$path = $this->files( $account )->published_path();
		$xml  = file_get_contents( $path );
		file_put_contents( $path, '<short' );
		$this->assertSame( '<short', $this->serve_download( $request, $response ) );
		file_put_contents( $path, $xml );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );

		// Abort reporting is a SAPI input. This fixture forces the known-abort result
		// after a complete write to prove the byte count cannot override it.
		Feed_Connection_Fixture::$status = CONNECTION_ABORTED;
		try {
			$this->assertSame( $xml, $this->fetch( $account )[1] );
		} finally {
			Feed_Connection_Fixture::$status = null;
		}
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );

		$started = time();
		$this->assertSame( $xml, $this->fetch( $account )[1] );
		$first = $gateway->feed_first_served_at( $account->id(), 'offer-1' );
		$this->assertIsInt( $first );
		$this->assertGreaterThanOrEqual( $started, $first );
		$this->assertLessThanOrEqual( time(), $first );
		$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );
		$this->assertNull( $gateway->feed_first_served_at( $other->id(), 'offer-1' ) );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'OFFER-1' ) );

		sleep( 1 ); // An overwrite on a later GET must be observable in Unix seconds.
		$this->submit( $account, 1, 2 );
		$this->build( $account );
		$this->fetch( $account );
		$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertSame( [], $this->flow_errors );
	}

	public function test_exposure_fences_aba_and_attributes_the_other_versions_in_last_good_xml(): void {
		global $wpdb;

		$account = $this->account( 'aba' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $account, 1, 2, 'A' );
		$this->build( $account );
		$files = $this->files( $account );
		$old = $files->publication()['generation'];
		[ $request, $response ] = $this->open_download( $account );

		$refs_table = $this->schema->table_name( 'feed_refs', $wpdb->prefix );
		$refs = new Feed_References( $wpdb, $refs_table, $this->schema->table_name( 'feed_items', $wpdb->prefix ) );
		$address = new Feed_Address( 'woodev-feed-test', $this->storage(), $this->accounts, $this->adapter, static function ( string $message ): void {
			throw new \RuntimeException( $message );
		}, $refs );
		$second = clone $request;
		$second_response = $address->download( $second );
		$this->assertSame( 200, $second_response->get_status() );

		$this->submit( $account, 1, 1, 'B' );
		$this->submit( $account, 1, 1, 'A' );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );

		$barrier = fopen( $files->path( 'readers.lock' ), 'c' );
		try {
			$this->assertFalse( flock( $barrier, LOCK_EX | LOCK_NB ), 'Publication waits for the open readers.' );
			$xml = $this->serve_download( $request, $response );
			$this->assertStringContainsString( '>A</item>', $xml );
			$first = $gateway->feed_first_served_at( $account->id(), 'offer-2' );
			$this->assertIsInt( $first );
			$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
			$this->assertSame( $xml, Feed_Connection_Fixture::capture( 'GET', $second_response->get_headers(), fn() => $address->serve( false, $second_response, $second, $this->server ) ) );
			$this->assertTrue( flock( $barrier, LOCK_EX | LOCK_NB ) );
			$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );
		} finally {
			fclose( $barrier );
		}

		$this->adapter->limit = 1;
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertSame( $old, $files->publication()['generation'] );
		$this->assertSame( $xml, $this->fetch( $account )[1] );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );

		$this->adapter->limit = 50_000;
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertNotSame( $old, $files->publication()['generation'] );
		$this->assertSame( $xml, $this->fetch( $account )[1], 'A-to-B-to-A has the same XML bytes.' );
		$this->assertIsInt( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );
		$this->assertSame( [], $this->flow_errors );
	}

	public function test_exposure_resumes_xml_and_membership_from_the_same_checkpoint(): void {
		global $wpdb;

		$account = $this->account( 'checkpoint' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $account, 1, 2, 'A' );
		$this->build( $account );
		$files = $this->files( $account );
		$old = $files->publication()['generation'];
		$this->submit( $account, 1, 1, 'B' );
		$this->adapter->pause_next_fragment = true;
		$this->assertSame( 'complete', $this->build( $account ) );
		$state = $files->read( 'build.json' );
		$this->assertSame( 1, $state['count'] );
		$this->assertSame( $old, $files->publication()['generation'] );

		// The draft membership can reach the database before the next checkpoint reaches disk.
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$refs_table = $this->schema->table_name( 'feed_refs', $wpdb->prefix );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, offer_version FROM %i WHERE account_id = %d AND article = %s', $table, $account->id(), 'offer-2' ), ARRAY_A );
		$refs = new Feed_References( $wpdb, $refs_table, $table );
		$refs->include_offers( $account->id(), $state['generation'], [ (int) $row['id'] => $row['offer_version'] ] );
		file_put_contents( $files->path( 'building' ), '<torn', FILE_APPEND );

		$this->assertStringNotContainsString( '>B</item>', $this->fetch( $account )[1] );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$first = $gateway->feed_first_served_at( $account->id(), 'offer-2' );
		$this->assertIsInt( $first );

		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( $state['generation'], $files->publication()['generation'] );
		$xml = $this->fetch( $account )[1];
		$this->assertStringContainsString( '>B</item>', $xml );
		$this->assertStringNotContainsString( '<torn', $xml );
		$this->assertIsInt( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );

		$wpdb->update( $refs_table, [ 'stamp' => 0 ], [ 'account_id' => $account->id(), 'kind' => 'generation', 'ref' => $old ] );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertFileDoesNotExist( $files->path( 'xml-' . $old ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE account_id = %d AND (owner = %s OR ref = %s)", $refs_table, $account->id(), $old, $old ) ) );
		$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );
		$this->assertSame( [], $this->flow_errors );
	}

	public function test_exposure_finalizes_against_the_open_inode_after_publication_can_move(): void {
		global $wpdb;

		$account = $this->account( 'delayed-finalizer' );
		$gateway = $this->adapter->export_gateway();
		$this->submit( $account, 1, 2, 'old' );
		$this->build( $account );
		$files = $this->files( $account );
		$old = $files->publication()['generation'];
		$this->submit( $account, 1, 1, 'new' );

		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$refs_table = $this->schema->table_name( 'feed_refs', $wpdb->prefix );
		$refs = new Feed_References( $wpdb, $refs_table, $table );
		$builder = new Feed_Builder( new Feed_Item_Store( $wpdb, $table ), $this->adapter, $refs );
		$old_path = $files->path( 'xml-' . $old );
		$saw_receipt = false;
		$interleave = function ( string $sql ) use ( &$interleave, &$saw_receipt, $files, $account, $old, $old_path, $refs_table, $builder, $wpdb ): string {
			if ( 0 !== strpos( $sql, 'UPDATE' ) || false === strpos( $sql, "kind = 'served'" ) || false === strpos( $sql, 'SET stamp =' ) ) {
				return $sql;
			}

			remove_filter( 'query', $interleave );
			$saw_receipt = true;
			$readers = fopen( $files->path( 'readers.lock' ), 'c' );
			try {
				$this->assertTrue( flock( $readers, LOCK_EX | LOCK_NB ), 'Receipt persistence cannot hold the publication reader barrier.' );
			} finally {
				fclose( $readers );
			}
			$this->assertSame( 'complete', $this->build( $account ) );
			$this->assertNotSame( $old, $files->publication()['generation'] );
			$wpdb->update( $refs_table, [ 'stamp' => 0 ], [ 'account_id' => $account->id(), 'kind' => 'generation', 'ref' => $old ] );
			$files->with_build_lock( fn() => $builder->collect_assets( $account->id(), $files ) );
			$this->assertFileExists( $old_path, 'Cleanup must leave the open generation while its receipt is pending.' );
			return $sql;
		};

		add_filter( 'query', $interleave );
		try {
			$this->assertStringNotContainsString( '>new</item>', $this->fetch( $account )[1] );
		} finally {
			remove_filter( 'query', $interleave );
		}
		$this->assertTrue( $saw_receipt );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'offer-1' ) );
		$first = $gateway->feed_first_served_at( $account->id(), 'offer-2' );
		$this->assertIsInt( $first );
		$stored = fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT first_served_at FROM %i WHERE account_id = %d AND article = %s', $table, $account->id(), 'offer-2' ) );
		$this->assertSame( '0', $stored(), 'A GET updates only the generation.' );

		$files->with_build_lock( fn() => $builder->collect_assets( $account->id(), $files ) );
		$this->assertSame( (string) $first, $stored(), 'Retirement folds the first receipt before removing membership.' );
		$this->assertFileDoesNotExist( $old_path );
		$this->assertSame( $first, $gateway->feed_first_served_at( $account->id(), 'offer-2' ) );
	}

	public function test_exposure_opt_out_discards_an_inherited_checkpoint_after_a_successful_legacy_build(): void {
		global $wpdb;

		$account = $this->account( 'opt-out' );
		$this->submit( $account, 1, 2, 'old' );
		$this->build( $account );
		$files = $this->files( $account );
		$previous = $files->published_path();
		$old_xml = file_get_contents( $previous );

		$this->submit( $account, 1, 1, 'new' );
		$this->adapter->pause_next_fragment = true;
		$this->build( $account );
		$state = $files->read( 'build.json' );
		$this->assertSame( 1, $state['count'] );
		$this->assertArrayHasKey( 'generation', $state );
		file_put_contents( $files->path( 'building' ), '<bad-checkpoint' );

		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$refs = new Feed_References( $wpdb, $this->schema->table_name( 'feed_refs', $wpdb->prefix ), $table );
		$legacy = new Fake_File_Adapter();
		$builder = new Feed_Builder( new Feed_Item_Store( $wpdb, $table ), $legacy, $refs );
		$legacy->temporary_tail_failure = true;
		try {
			$files->with_build_lock( function () use ( $account, $builder, $files, &$state ): void {
				$builder->step( $account, $files, $state );
			} );
			$this->fail( 'The first legacy build should fail before replacing the served file.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Temporary storage failure.', $error->getMessage() );
		}
		$this->assertSame( $previous, $files->published_path() );
		$this->assertSame( $old_xml, $this->fetch( $account )[1] );

		$legacy->temporary_tail_failure = false;
		$files->with_build_lock( function () use ( $account, $builder, $files, &$state ): void {
			$this->assertTrue( $builder->step( $account, $files, $state ) );
		} );
		$this->assertSame( [], $files->publication() );
		$this->assertSame( $files->path( 'published' ), $files->published_path() );
		$final = $this->fetch( $account )[1];
		$this->assertStringContainsString( '>new</item>', $final );
		$this->assertStringNotContainsString( '<bad-checkpoint', $final );
		$this->assertSame( 2, substr_count( $final, '<item ' ) );
	}

	public function test_exposure_requires_a_new_build_for_legacy_xml_and_tracks_a_price_only_edit(): void {
		$account = $this->account( 'legacy' );
		$product = new \WC_Product_Simple();
		$link_id = $this->manage( $account, $product, 'price-only' );
		$gateway = $this->adapter->export_gateway();

		$files = $this->files( $account );
		$legacy = file_get_contents( $files->published_path() );
		file_put_contents( $files->path( 'published' ), $legacy );
		$files->write( 'published.json', [] );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( $legacy, $this->fetch( $account )[1] );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( $legacy, $this->fetch( $account )[1] );
		$this->assertIsInt( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );
		$before = $this->stored_item( $account, $link_id );

		$product->set_regular_price( '42.75' );
		$product->set_price( '42.75' );
		$product->save();
		$this->refresh( $account );
		$this->assertSame( array_replace( $before, [ 'price' => '42.75' ] ), $this->stored_item( $account, $link_id ) );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );
		$this->assertSame( $legacy, $this->fetch( $account )[1] );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );

		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertStringContainsString( 'price="42.75"', $this->fetch( $account )[1] );
		$this->assertIsInt( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );

		wp_trash_post( $product->get_id() );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertStringContainsString( '<closed>', $this->fetch( $account )[1] );
		$this->assertIsInt( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );
		wp_untrash_post( $product->get_id() );
		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'price-only' ) );
	}

	public function test_exposure_ignores_asset_gets_and_is_erased_with_the_account(): void {
		global $wpdb;

		$account = $this->account( 'erase' );
		$other   = $this->account( 'keep' );
		$gateway = $this->adapter->export_gateway();
		foreach ( [ $account, $other ] as $seller ) {
			$product = new \WC_Product_Simple();
			$product->set_gallery_image_ids( [ $this->attachment( 'exposure' ) ] );
			$article = 'photo-' . $seller->id();
			$link_id = $this->manage( $seller, $product, $article );
			$this->refresh( $seller );
			$photo   = json_decode( $this->stored_item( $seller, $link_id )['item'], true )['urls'][0];
			$this->assertSame( 200, $this->request( $photo )[0]->get_status() );
			$this->assertNull( $gateway->feed_first_served_at( $seller->id(), $article ) );
			$this->assertSame( 200, $this->fetch( $seller )[0]->get_status() );
			$this->assertIsInt( $gateway->feed_first_served_at( $seller->id(), $article ) );
		}

		$url = $this->url( $account );
		$generation = $this->files( $account )->publication()['generation'];
		$first = $gateway->feed_first_served_at( $other->id(), 'photo-' . $other->id() );
		$plugin = $this->createMock( Marketplace_Plugin::class );
		$plugin->method( 'get_id' )->willReturn( 'feed-test' );
		$plugin->method( 'get_marketplace_adapter' )->willReturn( $this->adapter );
		$this->accounts->set_enabled( $account->id(), false );
		Deletion_Module::build( $plugin, $this->accounts, $wpdb )['job']->run( $account->id() );

		$this->assertNull( $gateway->feed_first_served_at( $account->id(), 'photo-' . $account->id() ) );
		$this->assertSame( 404, $this->request( $url )[0]->get_status() );
		$this->assertSame( $first, $gateway->feed_first_served_at( $other->id(), 'photo-' . $other->id() ) );
		$table = $this->schema->table_name( 'feed_refs', $wpdb->prefix );
		$refs = new Feed_References( $wpdb, $table, $this->schema->table_name( 'feed_items', $wpdb->prefix ) );
		$refs->complete_get( $account->id(), $generation, time() );
		$this->assertSame( [ $other->id() ], array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT account_id FROM {$table} WHERE kind IN ('offer', 'served')" ) ) );
	}

	private function open_download( Account $account ): array {
		$request = new \WP_REST_Request( 'GET', substr( $this->url( $account ), strlen( rest_url() ) - 1 ) );
		return [ $request, $this->server->dispatch( $request ) ];
	}

	private function serve_download( \WP_REST_Request $request, \WP_REST_Response $response, bool $served = false ): string {
		return Feed_Connection_Fixture::capture(
			$request->get_method(),
			$response->get_headers(),
			fn() => apply_filters( 'rest_pre_serve_request', $served, $response, $request, $this->server )
		);
	}

	public function test_local_feed_uses_normal_registration_admission_and_recovery(): void {
		global $wpdb;

		$account = $this->account( 'local-shop' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$product = $this->save_catalogue_product( 'local-article', [ $term ] );
		$links = $this->links();
		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$ledger = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );

		foreach ( [ 'poll_task', 'import_results_arrived', 'flush_stock', 'link_by_article', 'refresh_catalog', 'import_products' ] as $job ) {
			$this->assertFalse( has_action( 'woodev_feed_test_' . $job ), $job );
		}
		$this->assertNotFalse( has_action( 'woodev_feed_test_feed_export_sweep' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertFalse( $this->local_feed_ajax( $account, $product )['success'] );
		wp_set_current_user( $admin );
		$this->licensed = false;
		$this->assertFalse( $this->local_feed_ajax( $account, $product )['success'] );
		$this->licensed = true;
		$this->writes_allowed = false;
		$this->assertFalse( $this->local_feed_ajax( $account, $product )['success'] );
		$this->writes_allowed = true;
		$this->accounts->set_enabled( $account->id(), false );
		$this->assertFalse( $this->local_feed_ajax( $account, $product )['success'] );
		$this->assertNull( $links->find( $account->id(), $product->get_id() ) );
		$this->accounts->set_enabled( $account->id(), true );

		$this->assertTrue( $this->local_feed_ajax( $account, $product )['success'] );
		$link_id = $links->find( $account->id(), $product->get_id() )->link_id();
		$this->licensed = false;
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );
		$this->assertSame( Link_Record::STATE_QUEUED, $links->get( $link_id )->card_state() );
		$this->assertSame( 404, $this->fetch( $account )[0]->get_status() );
		$this->licensed = true;
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );

		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $link_id )->card_state() );
		$this->assertSame( [], $links->get( $link_id )->remote_ids() );
		$this->assertFalse( $links->get( $link_id )->is_created() );
		$this->assertSame( 'complete', $this->build( $account ) );
		$previous_xml = $this->fetch( $account )[1];
		$this->assertStringContainsString( 'local-article', $previous_xml );
		$first = $this->stored_item( $account, $link_id );

		$historical = $ledger->open( new Async_Task( $account->id(), Async_Task::KIND_IMPORT ), [ $link_id => 'local-article' ] );
		$ledger->mark_sending( $historical, 'historical-hash', [ $link_id ] );
		$ledger->accept_by_articles( $historical, 'historical-hash' );
		$wpdb->update( $table( 'links' ), [ 'offer_id_frozen' => 0 ], [ 'link_id' => $link_id ] );
		$product->set_sku( 'changed-shop-sku' );
		$product->set_name( 'Updated local item' );
		$product->save();
		$invalid = $this->save_catalogue_product( 'invalid snapshot', [ $term ] );
		$this->assertTrue( $this->local_feed_ajax( $account, $product )['success'] );
		$this->assertTrue( $this->local_feed_ajax( $account, $invalid )['success'] );
		$invalid_id = $links->find( $account->id(), $invalid->get_id() )->link_id();

		$interrupt = static function ( string $sql ): string {
			if ( false !== strpos( $sql, "SET `status` = 'staged'" ) ) {
				throw new Claim_Lost( 'Fixture stops after the snapshots commit.' );
			}
			return $sql;
		};
		add_filter( 'query', $interrupt );
		try {
			do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id, $invalid_id ], 0 );
		} finally {
			remove_filter( 'query', $interrupt );
		}

		$this->assertSame( Link_Record::STATE_SUBMITTED, $links->get( $link_id )->card_state() );
		$this->assertSame( 'build_failed', $links->last_error( $invalid_id )['code'] );
		$this->assertNull( $this->stored_item( $account, $invalid_id ) );
		$stored = $this->stored_item( $account, $link_id );
		$this->assertSame( $first['id'], $stored['id'] );
		$this->assertSame( 'local-article', $stored['article'] );
		$this->assertStringContainsString( 'Updated local item', $stored['item'] );
		$this->assertSame( $previous_xml, $this->fetch( $account )[1] );

		$interrupted = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT last_task_id FROM %i WHERE link_id = %d', $table( 'links' ), $link_id ) );
		$wpdb->update( $table( 'tasks' ), [ 'submitted_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ], [ 'task_id' => $interrupted ] );
		foreach ( $this->export_actions() as $old_action ) {
			\ActionScheduler::store()->cancel_action( $old_action );
		}
		do_action( 'woodev_feed_test_feed_export_sweep' );
		$this->assertSame( Link_Record::STATE_QUEUED, $links->get( $link_id )->card_state() );
		$pending = $this->export_actions();
		$retry = reset( $pending );
		$this->assertNotFalse( $retry );
		$retry_args = array_values( \ActionScheduler::store()->fetch_action( $retry )->get_args() );
		$this->assertSame( [ $account->id(), [ $link_id ], 1, $interrupted ], $retry_args );
		\ActionScheduler_QueueRunner::instance()->process_action( $retry, 'Local feed test' );
		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $link_id )->card_state() );
		$this->assertSame( $stored, $this->stored_item( $account, $link_id ) );

		$task = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(task_id) FROM %i', $table( 'tasks' ) ) );
		$this->assertSame( Async_Task::KIND_FEED_STAGE, $ledger->get( $task )->kind() );
		$this->assertSame( Async_Task::STATUS_DONE, $ledger->get( $task )->status() );
		$this->assertSame( Task_Ledger::ITEM_STAGED, $ledger->items( $task )[ $link_id ]['status'] );
		$this->assertFalse( $ledger->get( $task )->is_accepted() );
		$this->assertTrue( $ledger->get( $historical )->is_accepted_by_articles() );
		$this->assertSame( 'local-article', $ledger->sent_offer_id( $link_id ) );

		$this->adapter->temporary_tail_failure = true;
		$this->build( $account );
		$this->assertSame( $previous_xml, $this->fetch( $account )[1] );
		$this->adapter->temporary_tail_failure = false;
		$this->advance_backoff( $account );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( '<catalogue><item price="17.25">Updated local item</item></catalogue>', $this->fetch( $account )[1] );

		// An existing card keeps its actual identity and intermediate remote state through local admission.
		$wpdb->update( $table( 'links' ), [ 'card_state' => Link_Record::STATE_PRICE_SENT ], [ 'link_id' => $link_id ] );
		$wpdb->insert( $table( 'link_ids' ), [ 'link_id' => $link_id, 'id_name' => 'product_id', 'id_value' => 'confirmed-listing' ] );
		$this->assertTrue( $this->local_feed_ajax( $account, $product )['success'] );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );
		$this->assertSame( Link_Record::STATE_PRICE_SENT, $links->get( $link_id )->card_state() );
		$this->assertSame( 'confirmed-listing', $links->get( $link_id )->remote_id( 'product_id' ) );

		$product->set_name( 'Refreshed local item' );
		$product->save();
		do_action( 'woodev_feed_test_feed_daily' );
		$this->refresh( $account );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( '<catalogue><item price="17.25">Refreshed local item</item></catalogue>', $this->fetch( $account )[1] );
	}

	public function test_local_feed_variation_bulk_admission_and_admin_withdrawal(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$account = $this->account( 'local-bulk' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable fixture' );
		$parent->set_category_ids( [ $term ] );
		$parent->save();

		$variations = [];
		foreach ( [ 'Confirmed variation', 'Local variation' ] as $sku ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_sku( $sku );
			$variation->set_regular_price( '17.25' );
			$variation->save();
			$variations[] = $variation->get_id();
		}

		$links = $this->links();
		$confirmed = Link_Record::offer( $account->id(), $variations[0], $parent->get_id(), 'Confirmed variation', [ 'card_state' => Link_Record::STATE_PRICE_SENT ] );
		$this->assertTrue( $links->insert_if_absent( $confirmed ) );
		$link_id = $links->find( $account->id(), $variations[0] )->link_id();
		$refuse = static fn( $pre, string $hook ) => 'woodev_feed_test_export_batch' === $hook ? 0 : $pre;
		add_filter( 'pre_as_enqueue_async_action', $refuse, 10, 2 );
		try {
			$this->assertSame( 'error', $this->local_feed_ajax( $account, $parent, 'export', [ $variations[0] ] )['data']['tone'] );
		} finally {
			remove_filter( 'pre_as_enqueue_async_action', $refuse, 10 );
		}

		$this->assertSame( Link_Record::STATE_PRICE_SENT, $links->get( $link_id )->card_state() );
		$this->assertFalse( $links->get( $link_id )->initial_offer_id_frozen() );
		$this->assertNull( $links->get( $link_id )->feed_previous_state() );
		$this->assertSame( [], $this->export_actions() );
		$this->assertTrue( $this->local_feed_ajax( $account, $parent, 'export', $variations )['success'] );
		$local_id = $links->find( $account->id(), $variations[1] )->link_id();
		$this->assertTrue( $links->get( $link_id )->initial_offer_id_frozen() );
		$this->assertSame( Link_Record::STATE_PRICE_SENT, $links->get( $link_id )->feed_previous_state() );
		$this->assertTrue( $links->get( $local_id )->initial_offer_id_frozen() );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id, $local_id ], 0 );
		$this->assertSame( Link_Record::STATE_PRICE_SENT, $links->get( $link_id )->card_state() );
		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $local_id )->card_state() );

		$product = $this->save_catalogue_product( 'Simple staged product', [ $term ] );
		$never = $this->save_catalogue_product( 'Never staged product', [ $term ] );
		$site = $this->save_catalogue_product( 'Site table product', [ $term ] );
		foreach ( [ $product, $site ] as $staged ) {
			$this->assertTrue( $this->local_feed_ajax( $account, $staged )['success'] );
			$id = $links->find( $account->id(), $staged->get_id() )->link_id();
			do_action( 'woodev_feed_test_export_batch', $account->id(), [ $id ], 0 );
		}
		$product_link = $links->find( $account->id(), $product->get_id() )->link_id();
		$site_link = $links->find( $account->id(), $site->get_id() )->link_id();
		$this->assertSame( 'complete', $this->build( $account ) );
		$published = $this->fetch( $account )[1];

		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $never->get_id(), 0, 'never-staged' ) ) );
		$never_link = $links->find( $account->id(), $never->get_id() )->link_id();
		$wpdb->update( $this->schema->table_name( 'links', $wpdb->prefix ), [ 'offer_id_frozen' => 1 ], [ 'link_id' => $never_link ] );
		$this->assertFalse( $this->local_feed_ajax( $account, $never, 'detach' )['success'] );
		$links->set_state( $product_link, Link_Record::STATE_SUBMITTED );
		$this->assertFalse( $this->local_feed_ajax( $account, $product, 'detach' )['success'] );
		$this->assertSame( $published, $this->fetch( $account )[1] );

		$links->set_state( $product_link, Link_Record::STATE_UNLINKED );
		$this->assertTrue( $this->local_feed_ajax( $account, $product, 'detach' )['success'] );
		$this->assertSame( 'success', $this->local_feed_ajax( $account, $parent, 'detach', [ $variations[1] ] )['data']['tone'] );
		$provider = Site_Products_Module::provider( $this->local_plugin, $this->accounts, $wpdb );
		$result = $provider->apply( [ 'account_id' => (string) $account->id() ], Site_Products_Bulk::DETACH, [ Site_Products_Ids::row_id( $account->id(), $site->get_id() ) ], [] );
		$this->assertSame( 1, $result['accepted'] );

		foreach ( [ $product_link, $site_link, $local_id ] as $id ) {
			$this->assertNull( $this->stored_item( $account, $id ) );
			$this->assertFalse( $links->get( $id )->initial_offer_id_frozen() );
		}
		$this->assertSame( $published, $this->fetch( $account )[1] );
		$this->assertSame( 'complete', $this->build( $account ) );
		$final = $this->fetch( $account )[1];
		$this->assertSame( 1, substr_count( $final, '<item ' ) );
		foreach ( [ 'Simple staged product', 'Site table product', 'Local variation' ] as $withdrawn ) {
			$this->assertStringContainsString( '<closed><Id>' . $withdrawn . '</Id>', $final );
		}
	}

	/** @dataProvider local_recovery_tasks */
	public function test_local_feed_sweep_keeps_one_delayed_retry_and_exhausts_stale_work( bool $legacy ): void {
		global $wpdb;

		$account = $this->account( 'local-recovery' );
		$product = $this->save_catalogue_product( $legacy ? 'Legacy sweep fixture offer' : 'Stale local offer', [] );
		$links = $this->links();
		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $product->get_id(), 0, 'legacy-sent' ) ) );
		$link_id = $links->find( $account->id(), $product->get_id() )->link_id();
		$ledger = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		$kind = $legacy ? Async_Task::KIND_IMPORT : Async_Task::KIND_FEED_STAGE;
		$task_id = $ledger->open( new Async_Task( $account->id(), $kind ), [ $link_id => 'legacy-sent' ] );
		if ( $legacy ) {
			$ledger->mark_sending( $task_id, 'legacy-hash', [ $link_id ] );
			$ledger->accept_by_articles( $task_id, 'legacy-hash' );
		}
		$first_attempt = $legacy ? 0 : 1;
		$wpdb->update( $table( 'links' ), [
			'last_task_id' => $task_id,
			'card_state' => Link_Record::STATE_SUBMITTED,
		], [ 'link_id' => $link_id ] );
		$age = static function () use ( $wpdb, $table, $task_id ): void {
			$wpdb->update( $table( 'tasks' ), [
				'submitted_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				'last_polled_at' => null,
			], [ 'task_id' => $task_id ] );
		};
		$age();
		do_action( 'woodev_feed_test_feed_export_sweep' );
		$pending = $this->export_actions();
		$this->assertCount( 1, $pending );
		$retry = reset( $pending );
		$this->assertSame( [ $account->id(), [ $link_id ], $first_attempt, $task_id ], \ActionScheduler::store()->fetch_action( $retry )->get_args() );

		$this->writes_allowed = false;
		\ActionScheduler_QueueRunner::instance()->process_action( $retry, 'Local feed write hold' );
		$this->writes_allowed = true;
		$delayed = $this->export_actions();
		$this->assertCount( 1, $delayed );
		$this->assertGreaterThan( time() + 1800, \ActionScheduler::store()->fetch_action( reset( $delayed ) )->get_schedule()->get_date()->getTimestamp() );
		$age();
		do_action( 'woodev_feed_test_feed_export_sweep' );
		$this->assertSame( $delayed, $this->export_actions() );

		// Interrupt the delayed retry before it can claim a link for a new task.
		$break_open = static function ( string $sql ) use ( $table ): string {
			if ( 0 === strpos( $sql, 'INSERT INTO `' . $table( 'tasks' ) . '`' ) ) {
				throw new \RuntimeException( 'Fixture refuses to open the retry task.' );
			}
			return $sql;
		};
		add_filter( 'query', $break_open );
		try {
			\ActionScheduler_QueueRunner::instance()->process_action( reset( $delayed ), 'Local feed task-open failure' );
		} finally {
			remove_filter( 'query', $break_open );
		}
		$this->assertSame( $first_attempt + 1, $ledger->get( $task_id )->result()['local_retry']['attempt'] );
		$this->assertCount( 1, $this->export_actions() );
		$age();
		do_action( 'woodev_feed_test_feed_export_sweep' );
		$this->assertSame( $first_attempt + 1, $ledger->get( $task_id )->result()['local_retry']['attempt'] );
		foreach ( $this->export_actions() as $id ) {
			\ActionScheduler::store()->cancel_action( $id );
		}

		$refuse = static fn( $pre, int $at, string $hook ) => 'woodev_feed_test_export_batch' === $hook ? 0 : $pre;
		add_filter( 'pre_as_schedule_single_action', $refuse, 10, 3 );
		try {
			foreach ( range( $first_attempt + 2, 4 ) as $attempt ) {
				$age();
				do_action( 'woodev_feed_test_feed_export_sweep' );
				$this->assertSame( $attempt, $ledger->get( $task_id )->result()['local_retry']['attempt'] );
				$this->assertSame( Link_Record::STATE_QUEUED, $links->get( $link_id )->card_state() );
				$this->assertSame( [], $this->export_actions() );
			}
			$age();
			do_action( 'woodev_feed_test_feed_export_sweep' );
		} finally {
			remove_filter( 'pre_as_schedule_single_action', $refuse, 10 );
		}
		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $link_id )->card_state() );
		$this->assertSame( 'export_failed', $links->last_error( $link_id )['code'] );
		$this->assertSame( $legacy, $ledger->get( $task_id )->is_accepted_by_articles() );
		$this->assertSame( $legacy ? 'legacy-sent' : null, $ledger->sent_offer_id( $link_id ) );
	}

	public static function local_recovery_tasks(): array {
		return [
			'legacy import' => [ true ],
			'local staging' => [ false ],
		];
	}

	public function test_local_feed_refused_legacy_article_recovers_without_a_remote_card_error(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$account = $this->account( 'local-legacy-refusal' );
		$links = $this->links();
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), 1000000000, 0, 'legacy-article', [ 'card_state' => Link_Record::STATE_QUEUED ] ) ) );
		$link_id = (int) $wpdb->insert_id;
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );
		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $link_id )->card_state() );
		$this->assertSame( 'product_missing', $links->last_error( $link_id )['code'] );

		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$product = $this->save_catalogue_product( 'Corrected legacy offer', [ $term ] );
		$wpdb->update( $this->schema->table_name( 'links', $wpdb->prefix ), [ 'wc_product_id' => $product->get_id() ], [ 'link_id' => $link_id ] );
		$this->assertTrue( $this->local_feed_ajax( $account, $product )['success'] );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );
		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $link_id )->card_state() );
		$this->assertSame( '', $links->last_error( $link_id )['code'] );
		$this->assertNotNull( $this->stored_item( $account, $link_id ) );
	}

	public function test_local_feed_admission_refuses_manual_and_bulk_entry_points_for_only_the_selected_account(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$allowed = $this->account( 'admission-allowed' );
		$refused = $this->account( 'admission-refused' );
		$this->set_admission_settings( $allowed, [ 'fixture_seller' => 100, 'fixture_ack' => 100 ] );
		$this->set_admission_settings( $refused, [ 'fixture_seller' => 200, 'fixture_ack' => 100 ] );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$product = $this->save_catalogue_product( 'Admission simple', [ $term ] );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Admission variable' );
		$parent->set_category_ids( [ $term ] );
		$parent->save();
		$variations = [];
		foreach ( [ 'Admission red', 'Admission blue' ] as $sku ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_sku( $sku );
			$variation->set_regular_price( '17.25' );
			$variation->save();
			$variations[] = $variation->get_id();
		}

		$this->assertTrue( $this->local_feed_ajax( $allowed, $product )['success'] );
		$reason = Fake_Feed_Admission_Adapter::REFUSAL;
		$manual = $this->local_feed_ajax( $refused, $product );
		$this->assertFalse( $manual['success'] );
		$this->assertStringContainsString( $reason, $manual['data']['message'] );
		$one = $this->local_feed_ajax( $refused, $parent, 'export', [ $variations[0] ] );
		$this->assertStringContainsString( $reason, $one['data']['text'] );
		$native_action = 'woodev_' . $this->adapter->id() . '_bulk_' . $refused->id() . '_export';
		$native = get_echo( static function () use ( $native_action, $parent, $variations ): void {
			do_action( 'woocommerce_bulk_edit_variations', $native_action, [], $parent->get_id(), $variations );
		} );
		$this->assertStringContainsString( $reason, $native );

		$provider = Site_Products_Module::provider( $this->local_plugin, $this->accounts, $wpdb );
		$context = [ 'account_id' => (string) $refused->id() ];
		$selection = [ Site_Products_Ids::row_id( $refused->id(), $product->get_id() ), Site_Products_Ids::row_id( $refused->id(), $parent->get_id() ) ];
		$preview = $provider->preview( $context, Site_Products_Bulk::EXPORT, $selection, [] );
		$this->assertSame( 0, $preview['eligible'] );
		$this->assertSame( [ $reason ], array_column( $preview['groups'], 'reason' ) );
		$selected = $provider->apply( $context, Site_Products_Bulk::EXPORT, $selection, [] );
		$this->assertSame( 0, $selected['accepted'] );
		$this->assertSame( [ $reason ], array_column( $selected['groups'], 'reason' ) );

		$query = [ 'search' => '', 'filters' => [] ];
		foreach ( [ 'preview_matching', 'apply_matching' ] as $method ) {
			try {
				$provider->$method( $context, Site_Products_Bulk::EXPORT, $query, [] );
				$this->fail( 'An unacknowledged account must refuse a first-admission-only matching run.' );
			} catch ( Action_State_Exception $error ) {
				$this->assertSame( $reason, $error->getMessage() );
			}
		}

		foreach ( [ $product->get_id(), ...$variations ] as $id ) {
			$this->assertNull( $this->links()->find( $refused->id(), $id ) );
		}
		$this->assertCount( 1, $this->export_actions(), 'Only the other account queued an export.' );
		$this->assertFalse( as_has_scheduled_action( 'woodev_feed_test_bulk_run', null, 'woodev-feed-test' ) );
		$this->assertSame( 100, $this->accounts->get( $refused->id() )->setting( 'fixture_ack' ) );
		$this->assertSame( [], $this->flow_errors );
	}

	public function test_local_feed_admission_takeover_notice(): void {
		$this->assert_takeover_surfaces( true );
	}

	public function test_local_feed_admission_existing_links_without_takeover_notice(): void {
		$this->assert_takeover_surfaces( false );
		$names = new Screen_Names( $this->adapter->id(), 'Local feed test' );
		$this->assertFalse( has_action( 'wp_ajax_' . $names->variations_action() . '_takeover' ) );
	}

	public function test_local_feed_admission_native_takeover(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$allowed = $this->account( 'native-allowed' );
		$refused = $this->account( 'native-refused' );
		$other   = $this->account( 'native-new' );
		$this->set_admission_settings( $allowed, [ 'fixture_seller' => 100, 'fixture_ack' => 100 ] );
		$this->set_admission_settings( $refused, [ 'fixture_seller' => 200, 'fixture_ack' => 100 ] );
		$this->set_admission_settings( $other, [ 'fixture_seller' => 300, 'fixture_ack' => 300 ] );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Native variations' );
		$parent->set_category_ids( [ $term ] );
		$parent->save();
		$ids = [];
		foreach ( [ 'publish', 'private', 'draft' ] as $status ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_status( $status );
			$variation->set_regular_price( '17.25' );
			$ids[] = $variation->save();
		}

		$links = $this->links();
		foreach ( [ $allowed, $refused, $other ] as $account ) {
			$id = $other === $account ? $ids[2] : $ids[1];
			$this->assertTrue( $links->insert_if_absent( Link_Record::offer(
				$account->id(), $id, $parent->get_id(), 'external', [ 'is_created' => 1, 'card_state' => Link_Record::STATE_CREATED, 'remote_ids' => [ 'product_id' => '7001' ] ]
			) ) );
		}

		$names = new Screen_Names( $this->adapter->id(), 'Local feed test' );
		$request = static fn( Account $account ): array => [
			'security' => wp_create_nonce( 'bulk-edit-variations' ),
			'product_id' => (string) $parent->get_id(),
			'bulk_action' => 'woodev_' . $account->adapter_id() . '_bulk_' . $account->id() . '_export',
			'variations' => [ $ids[0] ], // Even if only a new row is visible, the preview must include the private child.
		];
		$preview = fn( Account $account ): array => json_decode(
			$this->capture_product_ajax( $names->variations_action() . '_takeover', $request( $account ) ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$allowed_notice = $preview( $allowed )['data'];
		$this->assertFalse( $allowed_notice['blocked'] );
		$this->assertStringContainsString( 'описание, фотографии и поля будут заменены', $allowed_notice['message'] );
		$this->assertSame( [ 'message' => Fake_Feed_Admission_Adapter::REFUSAL, 'blocked' => true ], $preview( $refused )['data'] );
		$this->assertSame( [ 'success' => true ], $preview( $other ), 'A draft child is outside the native action.' );

		$this->assertTrue( $links->insert_if_absent( Link_Record::offer(
			$refused->id(), $ids[0], $parent->get_id(), 'admitted', [ 'is_created' => 1, 'card_state' => Link_Record::STATE_CREATED, 'remote_ids' => [ 'product_id' => '7002' ] ]
		) ) );
		$admitted = $links->find( $refused->id(), $ids[0] );
		$this->assertSame( 1, $wpdb->insert(
			$this->schema->table_name( 'feed_items', $wpdb->prefix ),
			[
				'account_id' => $refused->id(),
				'link_id' => $admitted->link_id(),
				'article_hash' => hash( 'sha256', 'admitted' ),
				'article' => 'admitted',
				'item' => '{}',
				'price' => '17.25',
			]
		) );
		$this->assertSame( [ 'message' => Fake_Feed_Admission_Adapter::REFUSAL, 'blocked' => false ], $preview( $refused )['data'] );
		$this->assertCount( 0, $this->export_actions() );
		$this->assertNull( $this->stored_item( $allowed, $links->find( $allowed->id(), $ids[1] )->link_id() ) );

		$result = $this->capture_product_ajax( 'woocommerce_bulk_edit_variations', $request( $refused ) );
		$this->assertStringContainsString( Fake_Feed_Admission_Adapter::REFUSAL, $result );
		$this->assertCount( 1, $this->export_actions(), 'Only the already admitted offer can be queued.' );
		$this->assertNull( $this->stored_item( $refused, $links->find( $refused->id(), $ids[1] )->link_id() ) );
	}

	private function assert_takeover_surfaces( bool $enabled ): void {
		global $wpdb, $product_object;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$allowed = $this->account( 'takeover-allowed' );
		$refused = $this->account( 'takeover-refused' );
		$this->set_admission_settings( $allowed, [ 'fixture_seller' => 100, 'fixture_ack' => 100 ] );
		$this->set_admission_settings( $refused, [ 'fixture_seller' => 200, 'fixture_ack' => 100 ] );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$prefix   = $enabled ? 'Takeover' : 'Default export';
		$existing = $this->save_catalogue_product( $prefix . ' External existing', [ $term ] );
		$managed  = $this->save_catalogue_product( $prefix . ' Managed listing', [ $term ] );
		$new      = $this->save_catalogue_product( $prefix . ' New product', [ $term ] );
		$links    = $this->links();

		foreach ( [ $allowed, $refused ] as $account ) {
			$this->assertTrue( $links->insert_if_absent( Link_Record::offer(
				$account->id(), $existing->get_id(), 0, 'external', [ 'is_created' => 1, 'card_state' => Link_Record::STATE_CREATED, 'remote_ids' => [ 'product_id' => '7001' ] ]
			) ) );
		}
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer(
			$allowed->id(), $managed->get_id(), 0, 'managed', [ 'is_created' => 1, 'card_state' => Link_Record::STATE_CREATED, 'remote_ids' => [ 'product_id' => '7002' ] ]
		) ) );
		$managed_link = $links->find( $allowed->id(), $managed->get_id() );
		$this->assertSame( 1, $wpdb->insert(
			$this->schema->table_name( 'feed_items', $wpdb->prefix ),
			[
				'account_id' => $allowed->id(),
				'link_id' => $managed_link->link_id(),
				'article_hash' => hash( 'sha256', 'managed' ),
				'article' => 'managed',
				'item' => '{}',
				'price' => '17.25',
			]
		) );

		$warning = 'При экспорте товара, который уже есть на маркетплейсе, описание, фотографии и поля будут заменены данными магазина.';
		$refusal = Fake_Feed_Admission_Adapter::REFUSAL;
		$previous = $product_object;
		try {
			$product_object = $existing;
			$html = get_echo( static function (): void {
				do_action( 'woocommerce_product_data_panels' );
			} );
		} finally {
			$product_object = $previous;
		}
		$this->assertStringContainsString( 'data-woodev-mp-op="export"', $html );
		if ( $enabled ) {
			$this->assertStringContainsString( 'data-confirm="' . $warning, $html );
			$this->assertStringContainsString( 'После перехода удалите объявление из прежнего файла.', $html );
			$this->assertStringContainsString( 'Если удалить ссылку на прежний файл до переноса остальных позиций, они уйдут в архив.', $html );
			$this->assertStringContainsString( $refusal, $html );
		} else {
			$this->assertStringNotContainsString( $warning, $html );
			$this->assertStringNotContainsString( $refusal, $html );
			$this->assertStringContainsString( 'Обновить карточку', $html );
		}

		$provider = Site_Products_Module::provider( $this->local_plugin, $this->accounts, $wpdb );
		$query    = [ 'search' => '', 'filters' => [], 'page' => 1, 'per_page' => 20 ];
		foreach ( [ $allowed, $refused ] as $account ) {
			$context = [ 'account_id' => (string) $account->id() ];
			$existing_row = Site_Products_Ids::row_id( $account->id(), $existing->get_id() );
			$managed_row  = Site_Products_Ids::row_id( $account->id(), $managed->get_id() );
			$new_row      = Site_Products_Ids::row_id( $account->id(), $new->get_id() );
			$definition = Records_Definition::from_array( $provider->get_definition( $context ) );
			$body = Row_Normalizer::page( $definition, $provider->query( $context, $query ), 20 );
			$this->assertIsArray( $body );
			$rows = array_column( $body['rows'], null, 'id' );
			$tooltip = $rows[ $existing_row ]['cells']['state'][0]['value']['tooltip'] ?? '';
			if ( $enabled ) {
				$this->assertStringContainsString( $allowed === $account ? $warning : $refusal, $tooltip );
			} else {
				$this->assertStringNotContainsString( $warning, $tooltip );
				$this->assertStringNotContainsString( $refusal, $tooltip );
			}
			$this->assertStringNotContainsString( $warning, $rows[ $managed_row ]['cells']['state'][0]['value']['tooltip'] ?? '' );
			$this->assertStringNotContainsString( $warning, $rows[ $new_row ]['cells']['state'][0]['value']['tooltip'] ?? '' );

			$preview = $provider->preview( $context, Site_Products_Bulk::EXPORT, [ $existing_row ], [] );
			if ( $allowed === $account ) {
				$this->assertSame( 1, $preview['eligible'] );
				$matching = $provider->preview_matching( $context, Site_Products_Bulk::EXPORT, $query, [] );
				foreach ( [ $preview, $matching ] as $confirmation ) {
					if ( $enabled ) {
						$this->assertStringContainsString( $warning, implode( ' ', $confirmation['warnings'] ?? [] ) );
					} else {
						$this->assertArrayNotHasKey( 'warnings', $confirmation );
					}
				}
				$other = $provider->preview( $context, Site_Products_Bulk::EXPORT, [ $managed_row, $new_row ], [] );
				$this->assertStringNotContainsString( $warning, implode( ' ', $other['warnings'] ?? [] ) );
			} else {
				$this->assertSame( 0, $preview['eligible'] );
				$this->assertSame( [ $refusal ], array_column( $preview['groups'], 'reason' ) );
			}
		}

		$this->assertCount( 0, $this->export_actions() );
		$this->assertNull( $this->stored_item( $allowed, $links->find( $allowed->id(), $existing->get_id() )->link_id() ) );
	}

	public function test_local_feed_admission_rechecks_queued_rows_and_preserves_a_ready_offer(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$account = $this->account( 'admission-deferred' );
		$this->set_admission_settings( $account, [ 'fixture_seller' => 100, 'fixture_ack' => 100 ] );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$ready = $this->save_catalogue_product( 'Ready update', [ $term ] );
		$frozen = $this->save_catalogue_product( 'Queued first export', [ $term ] );
		$legacy = $this->save_catalogue_product( 'Provisional first export', [ $term ] );
		$links = $this->links();
		$this->assertTrue( $this->local_feed_ajax( $account, $ready )['success'] );
		$ready_id = $links->find( $account->id(), $ready->get_id() )->link_id();
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $ready_id ], 0 );
		$this->assertSame( 'complete', $this->build( $account ) );
		$original = $this->fetch( $account )[1];
		$this->assertStringContainsString( 'Ready update', $original );

		$this->assertTrue( $this->local_feed_ajax( $account, $frozen )['success'] );
		$frozen_id = $links->find( $account->id(), $frozen->get_id() )->link_id();
		$this->assertTrue( $links->get( $frozen_id )->initial_offer_id_frozen() );
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $legacy->get_id(), 0, 'old-provisional', [ 'card_state' => Link_Record::STATE_QUEUED ] ) ) );
		$legacy_id = $links->find( $account->id(), $legacy->get_id() )->link_id();
		$this->set_admission_settings( $account, [ 'fixture_seller' => 200 ] );
		$task_table = $this->schema->table_name( 'tasks', $wpdb->prefix );
		$before = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $task_table ) );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $frozen_id, $legacy_id ], 0 );
		$this->assertSame( $before, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $task_table ) ) );
		foreach ( [ $frozen_id, $legacy_id ] as $id ) {
			$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $id )->card_state() );
			$this->assertSame( Feed_Export_Admission::CODE, $links->last_error( $id )['code'] );
			$this->assertNull( $this->stored_item( $account, $id ) );
		}
		$this->assertFalse( $links->get( $legacy_id )->initial_offer_id_frozen() );
		$this->assertSame( 'old-provisional', $links->get( $legacy_id )->offer_id() );
		$this->assertSame( $original, $this->fetch( $account )[1] );

		// A snapshot predating article freezing still owns its original XML Id.
		$link_table = $this->schema->table_name( 'links', $wpdb->prefix );
		$wpdb->update( $link_table, [ 'offer_id_frozen' => 0 ], [ 'link_id' => $ready_id ] );
		$ready->set_sku( 'New SKU since publication' );
		$ready->set_name( 'Existing ready item edited' );
		$ready->save();
		$provider = Site_Products_Module::provider( $this->local_plugin, $this->accounts, $wpdb );
		$context = [ 'account_id' => (string) $account->id() ];
		$query = [ 'search' => '', 'filters' => [ 'category' => $term ] ];
		$this->assertSame( [ Fake_Feed_Admission_Adapter::REFUSAL ], $provider->preview_matching( $context, Site_Products_Bulk::EXPORT, $query, [] )['warnings'] );
		$run = $provider->apply_matching( $context, Site_Products_Bulk::EXPORT, $query, [] );
		$this->assertTrue( $run['queued'] );
		do_action( 'woodev_feed_test_bulk_run', $account->id(), $run['run']['id'] );
		$this->assertSame( Link_Record::STATE_QUEUED, $links->get( $ready_id )->card_state() );
		$this->assertSame( 'Ready update', $links->get( $ready_id )->offer_id() );
		$this->assertSame( Link_Record::STATE_UNLINKED, $links->get( $frozen_id )->card_state() );
		$wpdb->update( $link_table, [ 'offer_id_frozen' => 0 ], [ 'link_id' => $ready_id ] );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $ready_id ], 0 );
		$this->assertSame( 'Ready update', $links->get( $ready_id )->offer_id() );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertStringContainsString( 'Existing ready item edited', $this->fetch( $account )[1] );
		$this->assertTrue( $this->local_feed_ajax( $account, $ready, 'detach' )['success'] );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertStringContainsString( '<closed><Id>Ready update</Id>', $this->fetch( $account )[1] );

		$this->set_admission_settings( $account, [ 'fixture_ack' => 200 ] );
		$this->assertTrue( $this->local_feed_ajax( $account, $frozen )['success'] );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $frozen_id ], 0 );
		$this->assertNotNull( $this->stored_item( $account, $frozen_id ) );
	}

	public function test_local_feed_admission_auto_add_requires_both_choices_and_allows_existing_refresh(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$account = $this->account( 'admission-auto' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$this->set_admission_settings( $account, [ 'fixture_seller' => 100, 'fixture_ack' => 100 ] );
		$before = $this->export_actions();
		$ready = $this->save_catalogue_product( 'Refresh before', [ $term ] );
		$this->assertSame( $before, $this->export_actions(), 'Acknowledgement alone does not turn on auto-add.' );
		$this->assertTrue( $this->local_feed_ajax( $account, $ready )['success'] );
		$links = $this->links();
		$id = $links->find( $account->id(), $ready->get_id() )->link_id();
		$queued = array_diff( $this->export_actions(), $before );
		$this->assertCount( 1, $queued );
		\ActionScheduler_QueueRunner::instance()->process_action( reset( $queued ), 'Feed admission test' );
		$this->assertSame( 'complete', $this->build( $account ) );

		$this->set_admission_settings( $account, [ 'feed_auto_add' => true ] );
		$denied = $this->save_catalogue_product( 'Auto add denied', [ $term ] );
		$this->set_admission_settings( $account, [ 'fixture_seller' => 200 ] );
		$ready->set_name( 'Refresh after' );
		$ready->save();
		$this->refresh( $account );
		$this->assertNull( $links->find( $account->id(), $denied->get_id() ) );
		$this->assertSame( $before, $this->export_actions() );
		$this->assertStringContainsString( 'Refresh after', $this->stored_item( $account, $id )['item'] );

		$this->set_admission_settings( $account, [ 'fixture_ack' => 200 ] );
		$allowed = $this->save_catalogue_product( 'Auto add allowed', [ $term ] );
		$this->refresh( $account );
		$new = $links->find( $account->id(), $allowed->get_id() );
		$this->assertSame( Link_Record::STATE_QUEUED, $new->card_state() );
		$this->assertCount( 1, array_diff( $this->export_actions(), $before ) );
		$this->assertSame( [], $this->flow_errors );
	}

	private function set_admission_settings( Account $account, array $changes ): void {
		$this->assertTrue( $this->accounts->update_settings( $account->id(), static fn( array $settings ): array => array_replace( $settings, $changes ) ) );
	}

	public function test_local_feed_permanent_delete_retires_product_and_variation_links(): void {
		global $wpdb;

		[ $account, $term ] = $this->local_withdrawal_fixture();
		$product = $this->save_catalogue_product( 'known-product', [ $term ] );
		$links = $this->links();
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer(
			$account->id(), $product->get_id(), 0, 'known-product',
			[ 'card_state' => Link_Record::STATE_CREATED, 'remote_ids' => [ 'product_id' => '983211' ] ]
		) ) );
		$product_link = $this->stage_local_offer( $account, $product );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable fixture' );
		$parent->set_category_ids( [ $term ] );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_sku( 'draft-variation' );
		$variation->set_regular_price( '17.25' );
		$variation->save();
		$variation_link = $this->stage_local_offer( $account, $variation, $parent );

		$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $variation->get_id(), true ) );
		$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $product->get_id(), true ) );
		$this->assertNotNull( get_post( $parent->get_id() ) );
		$this->assertNull( $links->get( $product_link ) );
		$this->assertNull( $links->get( $variation_link ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE link_id = %d',
			$this->schema->table_name( 'link_ids', $wpdb->prefix ), $product_link
		) ) );

		$gateway = $this->adapter->export_gateway();
		$product_removal = $gateway->feed_removed_listing( $account->id(), '983211' );
		$this->assertSame( [ 'known-product', '983211', 'deleted', false ], [
			$product_removal['article'], $product_removal['listing_id'], $product_removal['reason'], $product_removal['tombstone'],
		] );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertStringContainsString( '<closed><Id>known-product</Id>', $this->fetch( $account )[1] );
		$variation_removal = $gateway->feed_removed_listing( $account->id(), '', 'draft-variation' );
		$this->assertSame( '', $variation_removal['listing_id'] );
		$this->assertSame( 'deleted', $variation_removal['reason'] );
		$this->assertTrue( $variation_removal['tombstone'] );
		$this->assertStringNotContainsString( 'draft-variation', $this->fetch( $account )[1] );
	}

	public function test_local_feed_draft_withdrawal_keeps_last_ready_file_during_failed_rebuild(): void {
		[ $account, $term ] = $this->local_withdrawal_fixture();
		$sibling = $this->save_catalogue_product( 'Ready sibling', [ $term ] );
		$this->stage_local_offer( $account, $sibling );
		$this->assertSame( 'complete', $this->build( $account ) );
		$previous = $this->fetch( $account )[1];

		$draft = $this->save_catalogue_product( 'Never available', [ $term ] );
		$this->stage_local_offer( $account, $draft );
		$this->adapter->refuse_closure = true;
		$refuse = static fn( string $sql ): string => false !== strpos( $sql, 'SET item.draft_only = 0' ) ? '' : $sql;
		add_filter( 'query', $refuse );
		try {
			$this->assertSame( 'failed', $this->build( $account ) );
		} finally {
			remove_filter( 'query', $refuse );
		}
		$this->assertSame( 'Could not write the catalogue references.', $this->status( $account )['error'] );
		$this->assertSame( $previous, $this->fetch( $account )[1] );

		$this->adapter->temporary_tail_failure = true;
		$this->assertTrue( $this->local_feed_ajax( $account, $draft, 'detach' )['success'] );
		$sibling->set_name( 'Updated sibling' );
		$sibling->save();
		$this->stage_local_offer( $account, $sibling );
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertStringContainsString( 'Temporary storage failure', $this->status( $account )['error'] );
		$this->assertSame( $previous, $this->fetch( $account )[1] );

		$this->adapter->temporary_tail_failure = false;
		$this->advance_backoff( $account );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( '<catalogue><item price="17.25">Updated sibling</item></catalogue>', $this->fetch( $account )[1] );
		$removed = $this->adapter->export_gateway()->feed_removed_listing( $account->id(), '', 'Never available' );
		$this->assertSame( 'unlinked', $removed['reason'] );
		$this->assertTrue( $removed['tombstone'] );
		$this->assertSame( 0, $this->closed_at( $account, 'Never available' ) );
		$this->assertSame( [], $this->status( $account )['pending_closures'] );
	}

	/** @dataProvider local_withdrawal_history */
	public function test_local_feed_withdrawal_requires_closure_when_history_is_not_draft_only( bool $published ): void {
		global $wpdb;

		[ $account, $term ] = $this->local_withdrawal_fixture();
		$suffix = $published ? 'ready' : 'legacy';
		$sibling_title = 'Sibling for ' . $suffix;
		$article = 'History fixture ' . $suffix;
		$sibling = $this->save_catalogue_product( $sibling_title, [ $term ] );
		$this->stage_local_offer( $account, $sibling );
		$this->assertSame( 'complete', $this->build( $account ) );
		$product = $this->save_catalogue_product( $article, [ $term ] );
		$link_id = $this->stage_local_offer( $account, $product );
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );

		if ( $published ) {
			// Publish a generation and change the price before any GET of that generation.
			$this->assertSame( 'complete', $this->build( $account ) );
		} else {
			// Upgraded snapshots carry no positive evidence, even when re-staged locally.
			$this->assertSame( 1, $wpdb->update( $table, [ 'draft_only' => 0 ], [ 'link_id' => $link_id ] ) );
		}
		$version = $wpdb->get_var( $wpdb->prepare( 'SELECT offer_version FROM %i WHERE link_id = %d', $table, $link_id ) );
		$product->set_regular_price( '21.50' );
		$product->set_price( '21.50' );
		$product->save();
		$this->stage_local_offer( $account, $product );
		$this->assertSame( '21.50', $this->stored_item( $account, $link_id )['price'] );
		$this->assertGreaterThan( (int) $version, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT offer_version FROM %i WHERE link_id = %d', $table, $link_id ) ) );

		$this->assertTrue( $this->local_feed_ajax( $account, $product, 'detach' )['success'] );
		$this->adapter->refuse_closure = true;
		$this->assertSame( 'failed', $this->build( $account ) );
		$expected = '<catalogue><item price="17.25">' . $sibling_title . '</item>'
			. ( $published ? '<item price="17.25">' . $article . '</item>' : '' ) . '</catalogue>';
		$this->assertSame( $expected, $this->fetch( $account )[1] );
		$this->assertSame( [ [ 'article' => $article, 'removed_reason' => 'unlinked' ] ], $this->status( $account )['pending_closures'] );
		$removed = $this->adapter->export_gateway()->feed_removed_listing( $account->id(), '', $article );
		$this->assertFalse( $removed['tombstone'] );
		$this->assertLessThan( 0, $this->closed_at( $account, $article ) );
	}

	public static function local_withdrawal_history(): array {
		return [
			'ready without a GET' => [ true ],
			'upgraded snapshot' => [ false ],
		];
	}

	public function test_local_feed_draft_in_held_generation_can_be_removed_before_release(): void {
		[ $account, $term ] = $this->local_withdrawal_fixture();
		$active = [];
		foreach ( [ 'First ready', 'Second ready', 'Remaining ready' ] as $sku ) {
			$product = $this->save_catalogue_product( $sku, [ $term ] );
			$active[] = $product;
			$this->stage_local_offer( $account, $product );
		}
		$this->assertSame( 'complete', $this->build( $account ) );
		$old = $this->fetch( $account )[1];
		$draft = $this->save_catalogue_product( 'Held draft', [ $term ] );
		$this->stage_local_offer( $account, $draft );
		add_filter( 'woodev_marketplace_feed_hold_min_removed', '__return_true' );
		add_filter( 'woodev_marketplace_feed_hold_removed_fraction', '__return_zero' );
		$this->assertTrue( $this->local_feed_ajax( $account, $active[0], 'detach' )['success'] );
		$this->assertTrue( $this->local_feed_ajax( $account, $active[1], 'detach' )['success'] );
		$this->assertSame( 'complete', $this->build( $account ) );
		$held = $this->status( $account )['hold']['candidate_id'];
		$this->assertSame( $old, $this->fetch( $account )[1] );

		$this->assertTrue( $this->local_feed_ajax( $account, $draft, 'detach' )['success'] );
		$gateway = $this->adapter->export_gateway();
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $held ) );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( $old, $this->fetch( $account )[1] );
		$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $this->status( $account )['hold']['candidate_id'] ) );
		$xml = $this->fetch( $account )[1];
		$this->assertStringContainsString( '<closed><Id>First ready</Id>', $xml );
		$this->assertStringContainsString( '>Remaining ready</item>', $xml );
		$this->assertStringNotContainsString( 'Held draft', $xml );
		$this->assertSame( 0, $this->closed_at( $account, 'Held draft' ) );
	}

	private function local_withdrawal_fixture(): array {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$account = $this->account( 'local-withdrawal' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		return [ $account, $term ];
	}

	private function stage_local_offer( Account $account, \WC_Product $product, ?\WC_Product_Variable $parent = null ): int {
		$result = $this->local_feed_ajax( $account, $parent ?? $product, 'export', null === $parent ? [] : [ $product->get_id() ] );
		$this->assertTrue( $result['success'] );
		$link_id = $this->links()->find( $account->id(), $product->get_id() )->link_id();
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );
		$this->assertNotNull( $this->stored_item( $account, $link_id ) );
		return $link_id;
	}

	private function register_local_plugin(): void {
		$plugin = $this->getMockBuilder( Marketplace_Plugin::class )
			->disableOriginalConstructor()
			->onlyMethods( [
				'get_marketplace_adapter', 'get_account_store', 'get_id', 'get_version', 'get_plugin_name',
				'get_download_id', 'get_license_instance', 'get_framework_assets_url', 'get_settings_url',
				'get_marketplace_admin_menu', 'get_marketplace_menu', 'get_file', 'account_write_gate', 'log_error', 'log_debug',
			] )->getMock();
		$license = $this->createMock( \Woodev_Plugins_License::class );
		$license->method( 'is_license_in_force' )->willReturnCallback( fn(): bool => $this->licensed );
		$plugin->method( 'get_license_instance' )->willReturn( $license );
		$plugin->method( 'get_download_id' )->willReturn( 9001 );
		$plugin->method( 'get_id' )->willReturn( 'feed-test' );
		$plugin->method( 'get_version' )->willReturn( '1.0' );
		$plugin->method( 'get_plugin_name' )->willReturn( 'Local feed test' );
		$plugin->method( 'get_framework_assets_url' )->willReturn( '' );
		$plugin->method( 'get_settings_url' )->willReturn( '' );
		$plugin->method( 'get_marketplace_adapter' )->willReturn( $this->adapter );
		$plugin->method( 'get_account_store' )->willReturn( $this->accounts );
		$plugin->method( 'account_write_gate' )->willReturn( fn(): bool => $this->writes_allowed );

		$this->local_plugin = $plugin;
		$screen = $GLOBALS['current_screen'] ?? null;
		set_current_screen( 'product' );
		try {
			$plugin->register_marketplace_flows();
		} finally {
			$GLOBALS['current_screen'] = $screen;
		}
	}

	private function local_feed_ajax( Account $account, \WC_Product $product, string $action = 'export', array $variations = [] ): array {
		$names = new Screen_Names( $this->adapter->id(), 'Local feed test' );
		$variation_action = [] !== $variations;
		$hook = $variation_action ? $names->variations_action() : $names->product_action();
		$nonce = $variation_action ? $names->variations_action() : $names->save_nonce() . '_' . $action;
		$body = $this->capture_product_ajax( $hook, [
			'op' => $action,
			'bulk_action' => $action,
			'variations' => $variations,
			'product_id' => (string) $product->get_id(),
			'account_id' => (string) $account->id(),
			'_wpnonce' => wp_create_nonce( $nonce ),
		] );
		return json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
	}

	private function capture_product_ajax( string $hook, array $params ): string {
		$posted = $_POST;
		$request = $_REQUEST;
		$_POST = $_REQUEST = $params;
		$buffer_level = ob_get_level();
		$ajax_die = static fn() => static function (): void {
			throw new \RuntimeException( 'Product AJAX fixture finished' );
		};
		// Avoid leaving the CLI SAPI with an HTTP status line when the REST download is captured later.
		$status_header = static fn(): string => 'X-Fixture-Status: captured';
		add_filter( 'status_header', $status_header );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $ajax_die );
		ob_start();
		try {
			do_action( 'wp_ajax_' . $hook );
			$this->fail( 'The registered product AJAX action did not answer.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Product AJAX fixture finished', $error->getMessage() );
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			remove_filter( 'wp_die_ajax_handler', $ajax_die );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'status_header', $status_header );
			$_POST = $posted;
			$_REQUEST = $request;
		}
	}

	public function test_opted_in_export_publishes_to_anonymous_account_address(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$other   = $this->account( 'two' );
		$this->assertNotSame( $this->url( $account ), $this->url( $other ) );

		[ $missing ] = $this->fetch( $account );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'no-store', $missing->get_headers()['Cache-Control'] );

		$product = new \WC_Product_Simple();
		$product->set_name( 'test' );
		$product->set_sku( 'offer-1' );
		$product->set_regular_price( '17.25' );
		$product->save();
		$links_table = $this->schema->table_name( 'links', $wpdb->prefix );
		$links       = new Wpdb_Link_Store( $wpdb, $links_table, $this->schema->table_name( 'link_ids', $wpdb->prefix ) );
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $product->get_id(), 0, 'offer-1', [ 'card_state' => Link_Record::STATE_QUEUED ] ) ) );
		$link_id = (int) $wpdb->insert_id;

		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link_id ], 0 );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $links->get( $link_id )->card_state() );
		$task_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT last_task_id FROM {$links_table} WHERE link_id = %d", $link_id ) );
		$ledger  = new Wpdb_Task_Ledger( $wpdb, $this->schema->table_name( 'tasks', $wpdb->prefix ), $this->schema->table_name( 'task_items', $wpdb->prefix ) );
		$this->assertTrue( $ledger->get( $task_id )->is_accepted_by_articles() );
		$this->assertNull( $ledger->get( $task_id )->remote_task_id() );
		$this->assertTrue( as_has_scheduled_action( 'woodev_feed_test_poll_task', [ $task_id, 0 ], 'woodev-feed-test' ) );
		$this->assertTrue( as_has_scheduled_action( 'woodev_feed_test_feed_build', [ $account->id() ], 'woodev-feed-test' ) );
		$this->build( $account );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertSame( [], $this->pending( $account, true ) );

		[ $response, $body ] = $this->fetch( $account );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'application/xml', $response->get_headers()['Content-Type'] );
		$this->assertSame( '<catalogue><item price="17.25">test</item></catalogue>', $body );
		$this->assertNull( $this->adapter->export_gateway()->feed_first_served_at( $account->id(), 'offer-1' ) );
		$this->assertSame( [], $this->files( $account )->publication(), 'The adapter did not opt into exposure.' );

		[ $head, $head_body ] = $this->fetch( $account, 'HEAD' );
		$this->assertSame( (string) strlen( $body ), $head->get_headers()['Content-Length'] );
		$this->assertSame( '', $head_body );
		$this->assertSame( [ 404, 200, 200 ], array_column( $this->status( $account )['fetches'], 'code' ) );
		$this->assertSame( [ 0, strlen( $body ), 0 ], array_column( $this->status( $account )['fetches'], 'bytes' ) );
		$this->assertSame( [ 'AF1 test', 'AF1 test', 'AF1 test' ], array_column( $this->status( $account )['fetches'], 'agent' ) );
		$this->assertGreaterThan( 0, $this->status( $account )['built_at'] );

		$this->assertSame( 404, $this->fetch( $other )[0]->get_status() );
		$this->assertSame( 404, $this->fetch( $account, 'GET', str_repeat( 'a', 64 ) )[0]->get_status() );
		$this->assertCount( 3, $this->status( $account )['fetches'], 'Bad tokens do not write to the log.' );

		for ( $i = 0; $i < 25; ++$i ) {
			$this->fetch( $account, 'HEAD' );
		}
		$this->assertCount( 25, $this->status( $account )['fetches'] );
	}

	public function test_auto_add_admits_only_new_mapped_offers_once(): void {
		$account = $this->account( 'auto-add' );
		$manual  = $this->account( 'manual' );
		$term    = self::factory()->term->create( [ 'taxonomy' => 'product_cat', 'name' => 'Fixture mapped category' ] );
		$this->map_feed_category( $term );
		$this->manage( $account, new \WC_Product_Simple(), 'existing' );
		$old_file = $this->fetch( $account )[1];

		$disabled = $this->save_catalogue_product( 'automatic-off', [ $term ] );
		$this->assertNull( $this->links()->find( $account->id(), $disabled->get_id() ) );
		$this->assertSame( [], $this->export_actions() );
		$this->assertSame( [], $this->pending_refreshes( $account ) );

		$auto = Accounts_Sections::setting_id( (string) $account->id(), 'feed_auto_add' );
		$settings = $this->feed_settings_controller();
		$this->save_feed_settings( $settings, [ $auto => true ] );
		$this->assertSame( [], $this->pending_refreshes( $account ), 'Changing the switch does not export the existing catalogue.' );

		$unmapped = $this->save_catalogue_product( 'automatic-unmapped', [] );
		$product  = $this->save_catalogue_product( 'automatic-on', [ $term ], 'draft' );
		$before   = get_post( $product->get_id() );
		$product->set_status( 'publish' );
		$product->save();
		$post = get_post( $product->get_id() );
		do_action( 'wp_after_insert_post', $post->ID, $post, true, $before );
		do_action( 'wp_after_insert_post', $post->ID, $post, true, $before );
		$this->refresh( $account );

		$this->assertNull( $this->links()->find( $account->id(), $disabled->get_id() ) );
		$this->assertNull( $this->links()->find( $account->id(), $unmapped->get_id() ) );
		$this->assertNull( $this->links()->find( $manual->id(), $post->ID ) );
		$link = $this->links()->find( $account->id(), $post->ID );
		$this->assertSame( Link_Record::STATE_QUEUED, $link->card_state() );

		// Delivery of the event twice, even on separate refresh ticks, admits one export batch.
		do_action( 'wp_after_insert_post', $post->ID, $post, true, $before );
		$this->refresh( $account );
		$actions = $this->export_actions();
		$this->assertCount( 1, $actions );
		$this->save_feed_settings( $settings, [ $auto => false ] );
		\ActionScheduler_QueueRunner::instance()->process_action( reset( $actions ), 'AF2c test' );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->links()->get( $link->link_id() )->card_state(), wp_json_encode( [ $this->links()->last_error( $link->link_id() ), $this->flow_errors ], JSON_UNESCAPED_UNICODE ) );
		$stored = $this->stored_item( $account, $link->link_id() );
		$this->assertSame( $old_file, $this->fetch( $account )[1] );
		$this->build( $account );
		$this->assertSame( 1, substr_count( $this->fetch( $account )[1], '>automatic-on</item>' ) );

		$this->save_feed_settings( $settings, [ $auto => true ] );
		do_action( 'wp_after_insert_post', $post->ID, $post, true, $before );
		$this->refresh( $account );
		$builds = $this->adapter->export_gateway()->builds;
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $link->link_id() ], 0 );
		$this->assertSame( $builds, $this->adapter->export_gateway()->builds );
		$this->assertSame( [], $this->export_actions() );
		$this->assertSame( $stored, $this->stored_item( $account, $link->link_id() ) );

		$cancelled = $this->save_catalogue_product( 'automatic-cancelled', [ $term ] );
		$this->save_feed_settings( $settings, [ $auto => false ] );
		$this->refresh( $account );
		$this->assertNull( $this->links()->find( $account->id(), $cancelled->get_id() ) );
		$this->assertSame( [], $this->export_actions() );
		$this->assertSame( [], $this->flow_errors );
	}

	public static function initial_article_facts(): array {
		return [ [ new Initial_Article_Fixture() ] ];
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_configured_initial_article_matches_manual_and_automatic_export( Initial_Article_Fixture $facts ): void {
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat', 'name' => 'Initial articles' ] );
		$this->map_feed_category( $term );
		$post_id = wp_insert_post( [ 'import_id' => 470, 'post_type' => 'product', 'post_status' => 'draft', 'post_title' => 'Initial article' ] );
		$this->assertSame( 470, $post_id );
		$product = new \WC_Product_Simple( $post_id );
		$product->set_sku( 'A-7' );
		$product->set_regular_price( '1234.50' );
		$product->set_price( '1234.50' );
		$product->set_category_ids( [ $term ] );
		$product->save();

		$pricing    = [ 'price_rule' => [ 'markup_kind' => 'percent', 'markup' => '20', 'rounding' => 'to_1' ] ];
		$manual_sku = $this->identity_account( 'manual-sku', 'sku', '', false, $pricing );
		$manual_woo = $this->identity_account( 'manual-woo', 'woo', 'shop-', false, $pricing );
		$auto_sku   = $this->identity_account( 'auto-sku', 'sku', '', true, $pricing );
		$auto_woo   = $this->identity_account( 'auto-woo', 'woo', 'shop-', true, $pricing );
		$before = get_post( $post_id );
		$product->set_status( 'publish' );
		$product->save();
		$post = get_post( $post_id );
		do_action( 'wp_after_insert_post', $post_id, $post, true, $before );

		$service = $this->identity_export( $this->links() );
		foreach ( [ $manual_sku, $manual_woo ] as $account ) {
			$this->assertTrue( $service->preview( $account, [ $post_id ] )->report_for( $post_id )->is_valid() );
			$this->assertNull( $this->links()->find( $account->id(), $post_id ) );
			$this->assertSame( [ $post_id ], $service->enqueue( $account, [ $post_id ] )['queued'] );
		}
		$this->refresh( $auto_sku );
		$this->refresh( $auto_woo );

		$articles = [ $manual_sku->id() => 'A-7', $auto_sku->id() => 'A-7', $manual_woo->id() => 'shop-470', $auto_woo->id() => 'shop-470' ];
		foreach ( $articles as $account_id => $article ) {
			$this->assertSame( $article, $this->links()->find( $account_id, $post_id )->frozen_offer_id() );
			$this->assertTrue( $this->accounts->update_settings( $account_id, static function ( array $settings ): array {
				return array_merge( $settings, [ 'identity_source' => 'woo', 'identity_prefix' => 'changed-' ] );
			} ) );
		}
		$product->set_sku( 'changed-sku' );
		$product->save();

		foreach ( $this->export_actions() as $action ) {
			\ActionScheduler_QueueRunner::instance()->process_action( $action, 'Initial article test' );
		}
		foreach ( $articles as $account_id => $article ) {
			$account = $this->accounts->get( $account_id );
			$link    = $this->links()->find( $account_id, $post_id );
			$this->assertSame( Link_Record::STATE_SUBMITTED, $link->card_state() );
			$stored = $this->stored_item( $account, $link->link_id() );
			$this->assertSame( $article, $stored['article'] );
			$this->assertSame( '1482.00', $stored['price'] );
			$this->build( $account );
			$this->assertStringContainsString( 'price="1482.00">Initial article', $this->fetch( $account )[1] );
		}

		// Re-queue before the next submission from an unsent local state.
		$link = $this->links()->find( $manual_sku->id(), $post_id );
		$this->links()->set_state( $link->link_id(), Link_Record::STATE_FAILED );
		$this->assertSame( [ $post_id ], $service->enqueue( $this->accounts->get( $manual_sku->id() ), [ $post_id ] )['queued'] );
		$this->assertSame( 'A-7', $this->links()->get( $link->link_id() )->offer_id() );
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_initial_article_honours_the_variation_pin_and_existing_identity( Initial_Article_Fixture $facts ): void {
		$sku = $this->identity_account( 'sku-required', 'sku' );
		$woo = $this->identity_account( 'id-without-sku', 'woo', 'shop-' );
		$too_long = $this->identity_account( 'long-prefix', 'woo', str_repeat( 'x', 100 ) );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable fixture' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '17.25' );
		$variation->save();
		$id = $variation->get_id();
		$service = $this->identity_export( $this->links() );

		foreach ( [ $sku, $too_long ] as $account ) {
			$this->assertSame( 'initial_offer_id_invalid', $service->preview( $account, [ $id ] )->report_for( $id )->first_error()['code'] );
			$this->assertSame( [], $service->enqueue( $account, [ $id ] )['queued'] );
			$this->assertNull( $this->links()->find( $account->id(), $id )->offer_id() );
		}
		$pinned = new Pinned_Offer_Id( $this->adapter->id(), $this->adapter->article_policy() );
		$pinned->store( $variation, $woo->id(), 'invalid pin' );
		$this->assertSame( [ $id ], $service->enqueue( $woo, [ $id ] )['queued'] );
		$this->assertSame( 'shop-' . $id, $this->links()->find( $woo->id(), $id )->offer_id() );

		$pinned->store( $variation, $sku->id(), 'explicit-pin' );
		$this->assertSame( [ $id ], $service->enqueue( $sku, [ $id ] )['queued'] );
		$this->assertSame( 'explicit-pin', $this->links()->find( $sku->id(), $id )->frozen_offer_id() );
		$pinned->store( $variation, $sku->id(), 'other-pin' );
		$this->assertTrue( $service->preview( $sku, [ $id ] )->report_for( $id )->is_valid() );
		$this->assertSame( 'explicit-pin', $this->links()->find( $sku->id(), $id )->offer_id() );

		$pinned->store( $variation, $too_long->id(), 'would-replace' );
		$links = $this->links();
		$adopted = $links->find( $too_long->id(), $id );
		$this->assertTrue( $links->adopt_card( $adopted->link_id(), [
			'offer_id' => 'ad-91',
			'remote_ids' => [ 'product_id' => 91 ],
			'state' => Link_Record::STATE_CREATED,
			'is_created' => true,
			'error_text' => '',
		] ) );
		$this->assertSame( [ $id ], $service->enqueue( $too_long, [ $id ] )['queued'] );
		$this->assertSame( 'ad-91', $links->get( $adopted->link_id() )->frozen_offer_id() );

		$variation->set_sku( 'invalid sku' );
		$variation->save();
		$bad_sku = $this->identity_account( 'invalid-sku', 'sku' );
		$this->assertSame( 'initial_offer_id_invalid', $service->preview( $bad_sku, [ $id ] )->report_for( $id )->first_error()['code'] );
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_competing_admission_uses_the_account_claim_and_preserves_the_winner( Initial_Article_Fixture $facts ): void {
		global $wpdb;

		$account = $this->identity_account( 'race', 'sku' );
		$isolated = $this->identity_account( 'isolated', 'sku' );
		$product = $this->save_catalogue_product( 'racing-sku', [] );
		$second_product = $this->save_catalogue_product( 'interleaving-product', [] );
		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$first = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$second = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			$links = new Wpdb_Link_Store( $first, $table( 'links' ), $table( 'link_ids' ) );
			$competing = new Wpdb_Link_Store( $second, $table( 'links' ), $table( 'link_ids' ) );
			$service = $this->identity_export( $links );
			$id = $product->get_id();
			$this->assertTrue( $service->preview( $account, [ $id ] )->report_for( $id )->is_valid() );

			// Inject the second connection's real admission after the first validated, before it writes.
			$winner_id = $id + 1_000_000;
			$result = $service->enqueue( $account, [ $id, $second_product->get_id() ], null, function ( \WC_Product $unit ) use ( $account, $competing, $winner_id, $id ): bool {
				if ( $id === $unit->get_id() ) {
					return true;
				}
				$this->assertTrue( $competing->insert_if_absent( Link_Record::offer( $account->id(), $winner_id, 0, '' ) ) );
				$winner = $competing->find( $account->id(), $winner_id );
				$this->assertTrue( $competing->queue( $winner->link_id(), 'racing-sku', true ) );

				return false;
			} );
			$this->assertSame( [], $result['queued'] );
			$this->assertSame( 'offer_id_taken', $result['report']->report_for( $id )->first_error()['code'] );
			$this->assertSame( $winner_id, $links->owner_of_article( $account->id(), 'racing-sku' )->wc_product_id() );
			$this->assertNull( $links->find( $account->id(), $id )->offer_id() );

			$this->assertSame( [ $id ], $service->enqueue( $isolated, [ $id ] )['queued'] );
			$isolated_link = $links->find( $isolated->id(), $id );
			$competing->queue( $isolated_link->link_id(), 'stale-candidate', true );
			$this->assertSame( 'racing-sku', $links->get( $isolated_link->link_id() )->frozen_offer_id() );
			$this->assertNull( $links->owner_of_article( $isolated->id(), 'stale-candidate' ) );

			// A stale validation must never attach its refusal to a different article already being submitted.
			$submitted = $this->identity_account( 'submitted-race', 'sku' );
			$service->enqueue( $submitted, [ $id, $second_product->get_id() ], null, function ( \WC_Product $unit ) use ( $submitted, $competing, $id, $winner_id ): bool {
				if ( $id === $unit->get_id() ) {
					return true;
				}

				$this->assertTrue( $competing->insert_if_absent( Link_Record::offer( $submitted->id(), $winner_id, 0, 'racing-sku' ) ) );
				$this->assertTrue( $competing->insert_if_absent( Link_Record::offer( $submitted->id(), $id, 0, 'already-sent', [ 'card_state' => Link_Record::STATE_SUBMITTED ] ) ) );

				return false;
			} );
			$sent = $links->find( $submitted->id(), $id );
			$this->assertSame( Link_Record::STATE_SUBMITTED, $sent->card_state() );
			$this->assertSame( 'already-sent', $sent->offer_id() );
			$this->assertSame( '', $links->last_error( $sent->link_id() )['text'] );
			$this->assertSame( $winner_id, $links->owner_of_article( $submitted->id(), 'racing-sku' )->wc_product_id() );
		} finally {
			$first->close();
			$second->close();
		}
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_upgraded_queued_articles_must_pass_admission_before_publication( Initial_Article_Fixture $facts ): void {
		global $wpdb;

		$account = $this->identity_account( 'upgraded', 'sku' );
		$links   = $this->links();
		$table   = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$ledger  = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		$invalid = $this->legacy_queued_offer( $account, '' );
		$taken   = $this->legacy_queued_offer( $account, 'already-owned' );
		$valid   = $this->legacy_queued_offer( $account, 'configured-new' );
		$sent    = $this->legacy_queued_offer( $account, 'changed-since-send' );
		$adopted = $this->legacy_queued_offer( $account, 'changed-since-adoption', [ 'product_id' => 91 ] );

		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), 900000, 0, 'already-owned' ) ) );
		$task = $ledger->open( new Async_Task( $account->id(), Async_Task::KIND_IMPORT ), [ $sent->link_id() => 'actual-sent-id' ] );
		$ledger->mark_sending( $task, 'prior-send', [ $sent->link_id() ] );

		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $invalid->link_id(), $taken->link_id(), $valid->link_id(), $sent->link_id(), $adopted->link_id() ], 0 );
		foreach ( [ [ $invalid, 'initial_offer_id_invalid' ], [ $taken, 'offer_id_taken' ] ] as [ $refused, $code ] ) {
			$row = $links->get( $refused->link_id() );
			$this->assertSame( Link_Record::STATE_FAILED, $row->card_state() );
			$this->assertFalse( $row->initial_offer_id_frozen() );
			$this->assertSame( $code, $links->last_error( $row->link_id() )['code'] );
		}
		$this->assertSame( 900000, $links->owner_of_article( $account->id(), 'already-owned' )->wc_product_id() );
		$stored = ( new Feed_Item_Store( $wpdb, $table( 'feed_items' ) ) )->page( $account->id(), 0, 10 );
		$this->assertCount( 3, $stored );
		foreach ( [ [ $valid, 'configured-new' ], [ $sent, 'actual-sent-id' ], [ $adopted, $adopted->offer_id() ] ] as [ $admitted, $article ] ) {
			$this->assertSame( $article, $links->get( $admitted->link_id() )->frozen_offer_id() );
			$this->assertSame( $article, $this->stored_item( $account, $admitted->link_id() )['article'] );
		}
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_upgraded_queued_article_retries_a_refused_freeze_before_publication( Initial_Article_Fixture $facts ): void {
		global $wpdb;

		$account = $this->identity_account( 'retry-upgrade', 'sku' );
		$queued  = $this->legacy_queued_offer( $account, 'configured-retry' );
		$failed_attempts = 0;
		$refuse = static function ( string $sql ) use ( &$failed_attempts ): string {
			if ( 0 === strpos( $sql, 'UPDATE ' ) && false !== strpos( $sql, 'offer_id_frozen = 1, last_task_id' ) ) {
				++$failed_attempts;
				return '';
			}
			return $sql;
		};
		add_filter( 'query', $refuse );
		try {
			do_action( 'woodev_feed_test_export_batch', $account->id(), [ $queued->link_id() ], 0 );
		} finally {
			remove_filter( 'query', $refuse );
		}

		$this->assertSame( 1, $failed_attempts );
		$current = $this->links()->get( $queued->link_id() );
		$this->assertSame( Link_Record::STATE_QUEUED, $current->card_state() );
		$this->assertSame( $queued->offer_id(), $current->offer_id() );
		$this->assertFalse( $current->initial_offer_id_frozen() );
		$items = new Feed_Item_Store( $wpdb, $this->schema->table_name( 'feed_items', $wpdb->prefix ) );
		$this->assertSame( [], $items->page( $account->id(), 0, 10 ) );
		$this->assertCount( 1, $this->export_actions() );
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $queued->link_id() ], 1 );
		$this->assertSame( 'configured-retry', $this->stored_item( $account, $queued->link_id() )['article'] );
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_unscheduled_initial_article_does_not_stay_frozen( Initial_Article_Fixture $facts ): void {
		$account = $this->identity_account( 'unscheduled', 'woo', 'first-' );
		$product = $this->save_catalogue_product( 'unscheduled-offer', [] );
		$links = $this->links();
		$export = $this->identity_export( $links );
		$refuse = static function ( $pre, string $hook ) {
			return 'woodev_feed_test_export_batch' === $hook ? 0 : $pre;
		};
		add_filter( 'pre_as_enqueue_async_action', $refuse, 10, 2 );
		try {
			$export->enqueue( $account, [ $product->get_id() ] );
			$this->fail( 'The scheduler must refuse this batch.' );
		} catch ( Export_Not_Scheduled $e ) {
			$row = $links->find( $account->id(), $product->get_id() );
			$this->assertSame( Link_Record::STATE_UNLINKED, $row->card_state() );
			$this->assertNull( $row->offer_id() );
			$this->assertFalse( $row->initial_offer_id_frozen() );
		} finally {
			remove_filter( 'pre_as_enqueue_async_action', $refuse, 10 );
		}

		$this->accounts->update_settings( $account->id(), static fn( array $settings ): array => [ 'identity_prefix' => 'second-' ] + $settings );
		$this->assertSame( [ $product->get_id() ], $export->enqueue( $this->accounts->get( $account->id() ), [ $product->get_id() ] )['queued'] );
		$this->assertSame( 'second-' . $product->get_id(), $links->find( $account->id(), $product->get_id() )->frozen_offer_id() );
	}

	/**
	 * @dataProvider initial_article_facts
	 */
	public function test_a_failed_admission_releases_earlier_unscheduled_articles( Initial_Article_Fixture $facts ): void {
		$account = $this->identity_account( 'partial-write', 'woo', 'first-' );
		$first = $this->save_catalogue_product( 'First unscheduled offer', [] )->get_id();
		$second = $this->save_catalogue_product( 'Second unscheduled offer', [] )->get_id();
		$links = $this->links();
		$writes = 0;
		$refuse = static function ( string $sql ) use ( &$writes ): string {
			if ( 0 === strpos( $sql, 'UPDATE ' ) && false !== strpos( $sql, 'offer_id_frozen = 1, last_task_id' ) && 2 === ++$writes ) {
				return '';
			}
			return $sql;
		};
		add_filter( 'query', $refuse );
		try {
			$this->identity_export( $links )->enqueue( $account, [ $first, $second ] );
			$this->fail( 'The second admission must throw.' );
		} catch ( Persistence_Exception $e ) {
			$this->assertSame( 2, $writes );
		} finally {
			remove_filter( 'query', $refuse );
		}

		foreach ( [ $first, $second ] as $product_id ) {
			$row = $links->find( $account->id(), $product_id );
			$this->assertSame( Link_Record::STATE_UNLINKED, $row->card_state() );
			$this->assertFalse( $row->initial_offer_id_frozen() );
			$this->assertNull( $row->offer_id() );
		}
		$this->assertSame( [], $this->export_actions() );
	}

	private function legacy_queued_offer( Account $account, string $sku, array $remote_ids = [] ): Link_Record {
		$product = $this->save_catalogue_product( 'Legacy queued offer', [] );
		$product->set_sku( $sku );
		$product->save();
		$links = $this->links();
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $product->get_id(), 0, 'legacy-' . $product->get_id(), [
			'card_state' => Link_Record::STATE_QUEUED,
			'remote_ids' => $remote_ids,
		] ) ) );
		$row = $links->find( $account->id(), $product->get_id() );
		$this->assertFalse( $row->initial_offer_id_frozen() );

		return $row;
	}

	private function identity_account( string $cabinet, string $source, string $prefix = '', bool $auto = false, array $extra = [] ): Account {
		$account = $this->account( $cabinet );
		$this->assertTrue( $this->accounts->update_settings( $account->id(), static function ( array $settings ) use ( $source, $prefix, $auto, $extra ): array {
			return array_merge( $settings, $extra, [
				'identity_source' => $source,
				'identity_prefix' => $prefix,
				'feed_auto_add' => $auto,
			] );
		} ) );

		return $this->accounts->get( $account->id() );
	}

	private function identity_export( Wpdb_Link_Store $links ): Export_Service {
		global $wpdb;

		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$ledger = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		$builder = new \ReflectionMethod( Site_Products_Module::class, 'export_contexts' );
		if ( PHP_VERSION_ID < 80100 ) {
			$builder->setAccessible( true );
		}
		$contexts = $builder->invoke( null, $this->adapter, $wpdb, $links, $ledger, $table );

		return new Export_Service( $links, $contexts, new Export_Scheduler( new Job_Names( 'feed-test' ) ), $this->adapter->export_facts(), new Export_Validator( [] ) );
	}

	public function test_auto_add_expands_a_newly_published_parent_using_its_category(): void {
		$account = $this->account( 'variation-auto-add' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$auto = Accounts_Sections::setting_id( (string) $account->id(), 'feed_auto_add' );
		$this->save_feed_settings( $this->feed_settings_controller(), [ $auto => true ] );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable fixture' );
		$parent->set_status( 'draft' );
		$parent->set_category_ids( [ $term ] );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_status( 'publish' );
		$variation->set_sku( 'variation-auto' );
		$variation->set_regular_price( '17.25' );
		$variation->save();
		$this->refresh( $account );
		$this->assertSame( [], $this->export_actions(), 'A variation of a draft is unavailable.' );

		wp_publish_post( $parent->get_id() );
		$this->refresh( $account );
		$this->assertNull( $this->links()->find( $account->id(), $parent->get_id() ) );
		$link = $this->links()->find( $account->id(), $variation->get_id() );
		$this->assertSame( Link_Record::STATE_QUEUED, $link->card_state() );
		$this->assertCount( 1, $this->export_actions() );
	}

	public function test_feed_category_settings_refuse_new_exports_and_withdraw_and_return_stored_items(): void {
		$account = $this->account( 'exclusions' );
		$mapped  = self::factory()->term->create( [ 'taxonomy' => 'product_cat', 'name' => 'Fixture mapped' ] );
		$excluded = self::factory()->term->create( [ 'taxonomy' => 'product_cat', 'name' => 'Fixture excluded', 'parent' => $mapped ] );
		$this->map_feed_category( $mapped );
		$product = $this->save_catalogue_product( 'previously-published', [ $mapped, $excluded ] );
		$id = $this->submit_position( $account, $product, 'same-id', '11093' );
		$this->build( $account );
		$published = $this->fetch( $account )[1];

		$auto = Accounts_Sections::setting_id( (string) $account->id(), 'feed_auto_add' );
		$categories = Accounts_Sections::setting_id( (string) $account->id(), 'feed_excluded_categories' );
		$settings = $this->feed_settings_controller();
		$user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		try {
			$schema = wp_json_encode( $settings->get_schema( new \WP_REST_Request( 'GET' ) )->get_data(), JSON_UNESCAPED_UNICODE );
			$non_file = wp_json_encode( $this->feed_settings_controller( false )->get_schema( new \WP_REST_Request( 'GET' ) )->get_data() );
		} finally {
			wp_set_current_user( $user );
		}
		$this->assertStringContainsString( 'Добавлять в файл новые товары сопоставленных категорий', $schema );
		$this->assertStringContainsString( 'Исключённые категории', $schema );
		$this->assertStringContainsString( 'Fixture mapped › Fixture excluded', $schema );
		$this->assertStringNotContainsString( $categories, $non_file );
		$this->assertStringNotContainsString( $auto, $non_file );

		$this->save_feed_settings( $settings, [ $auto => true ] );
		$queued = $this->save_catalogue_product( 'excluded-after-admission', [ $mapped, $excluded ] );
		$this->refresh( $account );
		$actions = $this->export_actions();
		$this->assertCount( 1, $actions );

		$user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		try {
			$this->assertFalse( is_admin() );
			$this->save_feed_settings( $settings, [ $categories => [ (string) $excluded ] ] );
			$params = $this->feed_parameters( $this->feed_settings_controller(), $account );
			$groups = array_column( $params['groups'], null, 'id' );
			$this->assertStringContainsString( 'уйдут в архив', $groups[ 'feed_' . $account->id() ]['notice'] );
		} finally {
			wp_set_current_user( $user );
		}
		$this->assertTrue( $this->accounts->get( $account->id() )->setting( 'feed_auto_add' ) );
		\ActionScheduler_QueueRunner::instance()->process_action( reset( $actions ), 'AF2c test' );
		$links = $this->links();
		$queued_id = $links->find( $account->id(), $queued->get_id() )->link_id();
		$this->assertSame( 'category_excluded', $links->last_error( $queued_id )['code'] );
		$this->assertSame( [ $excluded ], $this->accounts->get( $account->id() )->setting( 'feed_excluded_categories' ) );
		$this->assertSame( $published, $this->fetch( $account )[1] );
		$this->build( $account );
		$this->assertStringContainsString( '<Id>same-id</Id><DateEnd>', $this->fetch( $account )[1] );
		$this->assertSame( 'category_excluded', $this->adapter->export_gateway()->feed_removed_listing( $account->id(), '11093' )['reason'] );

		$new = $this->save_catalogue_product( 'refused', [ $mapped, $excluded ] );
		$this->refresh( $account );
		$this->assertNull( $this->links()->find( $account->id(), $new->get_id() ) );
		$this->assertSame( [], $this->export_actions() );

		$links->insert_if_absent( Link_Record::offer( $account->id(), $new->get_id(), 0, 'refused', [ 'card_state' => Link_Record::STATE_QUEUED ] ) );
		$new_id = $links->find( $account->id(), $new->get_id() )->link_id();
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $new_id ], 0 );
		$this->assertSame( 'category_excluded', $links->last_error( $new_id )['code'] );

		$product->set_name( 'updated while excluded' );
		$product->save();
		$this->save_feed_settings( $settings, [ $categories => [] ] );
		$this->assertSame( [], $this->accounts->get( $account->id() )->setting( 'feed_excluded_categories' ) );
		$this->assertStringContainsString( '<DateEnd>', $this->fetch( $account )[1] );
		$this->build( $account );
		$current = $this->fetch( $account )[1];
		$this->assertStringContainsString( '>updated while excluded</item>', $current );
		$last_good = $this->stored_item( $account, $id );
		$this->assertSame( 'same-id', $last_good['article'] );

		$this->save_feed_settings( $settings, [ $categories => [ (string) $excluded ] ] );
		$this->build( $account );
		$product->set_name( 'invalid snapshot' );
		$product->save();
		$this->save_feed_settings( $settings, [ $categories => [] ] );
		$this->build( $account );
		$this->assertSame( $current, $this->fetch( $account )[1] );
		$this->assertSame( $last_good, $this->stored_item( $account, $id ) );
		$this->assertSame( 'feed_rebuild_failed', $links->last_error( $id )['code'] );
		$this->assertSame( [], $this->export_actions() );
		$this->assertSame( [], $this->flow_errors );
	}

	public function test_deleted_exclusion_is_removed_from_the_settings_selection(): void {
		$account = $this->account( 'deleted-exclusion' );
		$deleted = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$kept = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$field = Accounts_Sections::setting_id( (string) $account->id(), 'feed_excluded_categories' );
		$this->save_feed_settings( $this->feed_settings_controller(), [ $field => [ (string) $deleted, (string) $kept ] ] );
		wp_delete_term( $deleted, 'product_cat' );

		$settings = $this->feed_settings_controller();
		$section = $this->feed_parameters( $settings, $account );
		$this->assertSame( [ (string) $kept ], $section['fields'][ $field ]['value'] );
		$selected = $section['fields'][ $field ]['value'];
		$this->save_feed_settings( $settings, [ $field => array_values( array_diff( $selected, [ (string) $kept ] ) ) ] );
		$this->assertSame( [], $this->accounts->get( $account->id() )->setting( 'feed_excluded_categories' ) );
	}

	public function test_publication_refusal_locks_settings_and_drops_unadmitted_work(): void {
		$account = $this->account( 'publication-refused' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$auto = Accounts_Sections::setting_id( (string) $account->id(), 'feed_auto_add' );
		$categories = Accounts_Sections::setting_id( (string) $account->id(), 'feed_excluded_categories' );
		$this->save_feed_settings( $this->feed_settings_controller(), [ $auto => true ] );
		$pending = $this->save_catalogue_product( 'before-refusal', [ $term ] );

		$this->assertTrue( $this->accounts->set_part_states_for_credentials( $account->id(), $account->credentials(), [ Part_State::refused( Account_Part::PUBLICATION, 'Fixture access denied' ) ] ) );
		$blocked = $this->save_catalogue_product( 'during-refusal', [ $term ] );
		$controller = $this->feed_settings_controller();
		$fields = $this->feed_parameters( $controller, $account )['fields'];
		foreach ( [ $auto, $categories ] as $field ) {
			$this->assertTrue( $fields[ $field ]['disabled'] );
			$this->assertNotEmpty( $fields[ $field ]['disabled_reason'] );
		}
		$this->save_feed_settings( $controller, [ $auto => false, $categories => [ (string) $term ] ] );
		$current = $this->accounts->get( $account->id() );
		$this->assertTrue( $current->setting( 'feed_auto_add' ) );
		$this->assertSame( [], $current->setting( 'feed_excluded_categories', [] ) );

		// Restore access before the queued refresh even runs.
		$this->assertTrue( $this->accounts->set_part_states_for_credentials( $account->id(), $account->credentials(), [ Part_State::available( Account_Part::PUBLICATION ) ] ) );
		$this->refresh( $account );
		$this->assertNull( $this->links()->find( $account->id(), $pending->get_id() ) );
		$this->assertNull( $this->links()->find( $account->id(), $blocked->get_id() ) );
		$this->assertSame( [], $this->export_actions() );
		$new = $this->save_catalogue_product( 'after-restoring-access', [ $term ] );
		$this->refresh( $account );
		$this->assertSame( Link_Record::STATE_QUEUED, $this->links()->find( $account->id(), $new->get_id() )->card_state() );
	}

	public function test_woocommerce_admin_adds_a_variation_only_after_its_first_save(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-product-data.php';

		$account = $this->account( 'admin-variation' );
		$term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $term );
		$auto = Accounts_Sections::setting_id( (string) $account->id(), 'feed_auto_add' );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Admin variable fixture' );
		$parent->set_status( 'publish' );
		$parent->set_category_ids( [ $term ] );
		$parent->save();
		$this->save_feed_settings( $this->feed_settings_controller(), [ $auto => true ] );

		$user = get_current_user_id();
		$post = $GLOBALS['post'] ?? null;
		$posted = $_POST;
		$request = $_REQUEST;
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$ajax_die = static fn() => static function (): void {
			throw new \RuntimeException( 'WooCommerce AJAX fixture finished' );
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $ajax_die );
		try {
			$_POST = $_REQUEST = [
				'security' => wp_create_nonce( 'add-variation' ),
				'post_id'  => (string) $parent->get_id(),
				'loop'     => '0',
			];
			ob_start();
			try {
				do_action( 'wp_ajax_woocommerce_add_variation' );
			} catch ( \RuntimeException $error ) {
				$this->assertSame( 'WooCommerce AJAX fixture finished', $error->getMessage() );
			} finally {
				ob_end_clean();
			}

			$children = get_posts(
				[
					'post_type'   => 'product_variation',
					'post_status' => 'publish',
					'post_parent' => $parent->get_id(),
					'fields'      => 'ids',
				]
			);
			$this->assertCount( 1, $children );
			$id = $children[0];
			foreach ( $this->pending_refreshes( $account ) as $action ) {
				\ActionScheduler_QueueRunner::instance()->process_action( $action, 'AF2c test' );
			}

			// Allow the scheduler to run between the Add variation and Save changes requests.
			$provisional = $this->export_actions();
			foreach ( $provisional as $action ) {
				\ActionScheduler_QueueRunner::instance()->process_action( $action, 'AF2c test' );
			}

			$_POST = [
				'variable_post_id'       => [ $id ],
				'variable_enabled'       => [ 'on' ],
				'variable_sku'           => [ 'admin-variation-ready' ],
				'variable_regular_price' => [ '19.25' ],
			];
			\WC_Meta_Box_Product_Data::save_variations( $parent->get_id(), get_post( $parent->get_id() ) );
			$this->assertSame( 'admin-variation-ready', wc_get_product( $id )->get_sku() );
			$this->refresh( $account );
			$link = $this->links()->find( $account->id(), $id );
			$this->assertSame( Link_Record::STATE_QUEUED, $link ? $link->card_state() : null );
			$this->assertSame( [], $provisional );
			$this->assertCount( 1, $this->export_actions() );
		} finally {
			remove_filter( 'wp_die_ajax_handler', $ajax_die );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST = $posted;
			$_REQUEST = $request;
			$GLOBALS['post'] = $post;
			wp_set_current_user( $user );
		}
	}

	public function test_manual_preview_and_enqueue_match_direct_category_exclusions(): void {
		global $wpdb;

		$account = $this->account( 'manual-exclusions' );
		$parent = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$child = self::factory()->term->create( [ 'taxonomy' => 'product_cat', 'parent' => $parent ] );
		$this->map_feed_category( $parent );
		$product = $this->save_catalogue_product( 'child-category-fixture', [ $child ] );
		$id = $product->get_id();
		$field = Accounts_Sections::setting_id( (string) $account->id(), 'feed_excluded_categories' );
		$settings = $this->feed_settings_controller();
		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$ledger = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		$builder = new \ReflectionMethod( Site_Products_Module::class, 'export_contexts' );
		if ( PHP_VERSION_ID < 80100 ) {
			$builder->setAccessible( true );
		}
		$contexts = $builder->invoke( null, $this->adapter, $wpdb, $this->links(), $ledger, $table );
		$service = new Export_Service( $this->links(), $contexts, new Export_Scheduler( new Job_Names( 'feed-test' ) ), $this->adapter->export_facts(), new Export_Validator( [] ) );

		// Mapping walks up to the parent, but exclusions use only the assigned categories.
		$this->save_feed_settings( $settings, [ $field => [ (string) $parent ] ] );
		$this->assertTrue( $service->preview( $this->accounts->get( $account->id() ), [ $id ] )->report_for( $id )->is_valid() );
		$this->save_feed_settings( $settings, [ $field => [ (string) $child ] ] );
		$current = $this->accounts->get( $account->id() );
		$preview = $service->preview( $current, [ $id ] )->report_for( $id );
		$this->assertSame( 'category_excluded', $preview->first_error()['code'] );
		$admission = $service->enqueue( $current, [ $id ] );
		$this->assertSame( $preview->errors(), $admission['report']->report_for( $id )->errors() );
		$this->assertSame( [], $admission['queued'] );
		$this->assertNull( $this->links()->find( $account->id(), $id ) );
		$this->assertSame( [], $this->export_actions() );

		$this->save_feed_settings( $settings, [ $field => [ (string) $parent ] ] );
		$this->submit_position( $account, $product, 'child-only', '11094' );
		$this->build( $account );
		$this->assertStringContainsString( '>child-only</item>', $this->fetch( $account )[1] );
		$this->save_feed_settings( $settings, [ $field => [ (string) $child ] ] );
		$this->build( $account );
		$this->assertStringContainsString( '<Id>child-only</Id><DateEnd>', $this->fetch( $account )[1] );	}

	public function test_a_broken_publication_candidate_does_not_block_other_refresh_work(): void {
		$account = $this->account( 'one-broken-candidate' );
		$bad_term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$good_term = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$this->map_feed_category( $bad_term, 731 );
		$this->map_feed_category( $good_term );
		$managed = $this->save_catalogue_product( 'managed-before', [ $good_term ] );
		$managed_id = $this->manage( $account, $managed, 'managed-fixture' );

		$this->adapter->catalog_override = new class() implements Conditional_Catalog_Schema {
			public function categories(): array { return []; }
			public function fields( array $remote_category ): array { return []; }
			public function search_dictionary( Field_Definition $field, string $term ): array { return []; }

			public function field_rules( array $remote_category ): array {
				if ( 731 === (int) $remote_category['id'] ) {
					throw new \InvalidArgumentException( 'Invalid rules in fixture category 731' );
				}
				return [];
			}
		};
		$auto = Accounts_Sections::setting_id( (string) $account->id(), 'feed_auto_add' );
		$this->save_feed_settings( $this->feed_settings_controller(), [ $auto => true ] );
		$broken = $this->save_catalogue_product( 'broken-candidate', [ $bad_term ] );
		$good = $this->save_catalogue_product( 'next-candidate', [ $good_term ] );
		$managed->set_name( 'normal refresh alongside publications' );
		$managed->save();
		$this->refresh( $account );

		$this->assertSame( Link_Record::STATE_QUEUED, $this->links()->find( $account->id(), $good->get_id() )->card_state() );
		$this->assertStringContainsString( 'normal refresh alongside publications', $this->stored_item( $account, $managed_id )['item'] );
		$this->assertSame( [ 'Cannot automatically export product ' . $broken->get_id() . ': Invalid rules in fixture category 731' ], $this->flow_errors );
	}

	private function feed_parameters( \Woodev_REST_API_Settings_Page $controller, Account $account ): array {
		$user = get_current_user_id();
		try {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
			}
			$schema = $controller->get_schema( new \WP_REST_Request( 'GET' ) )->get_data();
		} finally {
			wp_set_current_user( $user );
		}

		$tabs = array_column( $schema['tabs'], null, 'id' );
		$sections = array_column( $tabs['feed-test-parameters']['sections'], null, 'id' );

		return $sections[ Accounts_Sections::params_section_id( $account->id() ) ];
	}

	private function feed_settings_controller( bool $file = true ): \Woodev_REST_API_Settings_Page {
		$adapter = $file ? $this->adapter : new Fake_Marketplace_Adapter( null, [ 'id' => $this->adapter->id() ] );
		$plugin = $this->createMock( Marketplace_Plugin::class );
		$plugin->method( 'get_id' )->willReturn( 'feed-test' );
		$plugin->method( 'get_marketplace_adapter' )->willReturn( $adapter );

		$registry = new Settings_Page_Registry();
		foreach ( Settings_Module::providers_for( $plugin, $this->accounts ) as $provider ) {
			$registry->register_service( $provider );
		}

		return new \Woodev_REST_API_Settings_Page( $registry );
	}

	private function save_feed_settings( \Woodev_REST_API_Settings_Page $controller, array $values ): void {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'provider_id', 'feed-test-parameters' );
		$request->set_param( 'values', $values );
		$response = $controller->save( $request );
		$this->assertNotWPError( $response );
		$this->assertTrue( $response->get_data()['saved'] );
	}

	private function map_feed_category( int $term, int $remote_category = 73 ): void {
		global $wpdb;

		$mappings = new Wpdb_Mapping_Store( $wpdb, $this->schema->table_name( 'mappings', $wpdb->prefix ), $this->schema->table_name( 'mapping_terms', $wpdb->prefix ) );
		$mapping = $mappings->create( 'Mapped category', null, [ 'id' => $remote_category ], null, [] );
		$mappings->replace_terms( $mapping, [ $term ] );
	}

	private function save_catalogue_product( string $name, array $categories, string $status = 'publish' ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_sku( $name );
		$product->set_regular_price( '17.25' );
		$product->set_category_ids( $categories );
		$product->set_status( $status );
		$product->save();

		return $product;
	}

	private function export_actions(): array {
		return as_get_scheduled_actions(
			[
				'hook'   => 'woodev_feed_test_export_batch',
				'group'  => 'woodev-feed-test',
				'status' => 'pending',
			],
			'ids'
		);
	}

	public function test_publication_survives_salt_rotation_and_reopening_the_storage(): void {
		$account = $this->account( 'one' );
		$url     = $this->url( $account );
		$this->submit( $account, 1, 1 );
		$this->build( $account );
		$files = $this->files( $account );
		$path  = $files->path( 'published' );
		$this->assertStringStartsWith( $this->directory . '/woodev-feed-', $path );
		$this->assertStringNotContainsString( substr( $url, -64 ), $path );
		$this->assertFileExists( $path );
		$this->assertFileExists( dirname( $path, 2 ) . '/index.html' );

		add_filter( 'salt', static fn(): string => 'changed-auth-salt' );
		$this->assertSame( $url, $this->url( $account ) );
		$this->assertSame( $path, $this->files( $account )->path( 'published' ) );
		$this->assertSame( 200, $this->request( $url )[0]->get_status() );
	}

	/**
	 * @dataProvider order_stores
	 */
	public function test_product_lifecycle_in_both_order_stores( bool $hpos ): void {
		$account = $this->account( 'one' );
		[ $product, $link_id ] = $this->managed_item( $account, 'lifecycle', '10021' );
		$gateway = $this->adapter->export_gateway();
		$active  = '<catalogue><item price="17.25">lifecycle</item></catalogue>';
		$closed  = '<catalogue><closed><Id>lifecycle</Id><DateEnd>2000-01-01</DateEnd></closed></catalogue>';
		$this->build( $account );
		$this->assertSame( $active, $this->fetch( $account )[1] );

		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		$product->save();
		$this->sell_last_item( $product, $hpos );
		$this->assertSame( 0, (int) wc_get_product( $product->get_id() )->get_stock_quantity() );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->build( $account );
		$this->assertSame( $active, $this->fetch( $account )[1] );

		wp_trash_post( $product->get_id() );
		$this->build( $account );
		$this->assertSame( $closed, $this->fetch( $account )[1] );
		wp_untrash_post( $product->get_id() );
		$this->build( $account );
		$this->assertSame( $active, $this->fetch( $account )[1] );

		foreach ( [ 'draft', 'pending', 'private' ] as $status ) {
			wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => $status ] );
			$this->build( $account );
			$this->assertSame( $closed, $this->fetch( $account )[1], $status );
			wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'publish' ] );
			$this->build( $account );
			$this->assertSame( $active, $this->fetch( $account )[1], $status );
		}

		$category = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$other    = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		wp_set_object_terms( $product->get_id(), [ $other, $category ], 'product_cat' );
		$this->accounts->update_settings( $account->id(), static fn( array $settings ): array => [ 'feed_excluded_categories' => [ $category ] ] + $settings );
		$gateway->feed_categories_changed( $account->id() );
		$this->build( $account );
		$this->assertSame( $closed, $this->fetch( $account )[1] );
		$this->assertSame( 'category_excluded', $gateway->feed_removed_listing( $account->id(), '10021' )['reason'] );
		wp_remove_object_terms( $product->get_id(), [ $category ], 'product_cat' );
		$this->build( $account );
		$this->assertSame( $active, $this->fetch( $account )[1] );

		$this->assertSame( 'lifecycle', $this->links()->get( $link_id )->offer_id() );
		$this->assertNull( $gateway->feed_removed_listing( $account->id(), '10021', 'lifecycle' ) );
	}

	public static function order_stores(): array {
		return [ 'CPT' => [ false ], 'HPOS' => [ true ] ];
	}

	private function sell_last_item( \WC_Product $product, bool $hpos ): void {
		if ( $hpos ) {
			$store = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class );
			dbDelta( $store->get_database_schema() );
		}

		// Configure the datastore only after the link store's own transaction is complete.
		$options = [
			'woocommerce_custom_orders_table_data_sync_enabled' => 'no',
			'woocommerce_manage_stock' => 'yes',
			'woocommerce_custom_orders_table_enabled' => $hpos ? 'yes' : 'no',
		];
		$before = [];
		$order  = null;
		try {
			foreach ( $options as $name => $value ) {
				$before[ $name ] = get_option( $name );
				update_option( $name, $value );
			}
			$this->assertSame( $hpos, \Woodev_Plugin_Compatibility::is_hpos_enabled() );
			$order = wc_create_order();
			$order->add_product( $product );
			$order->save();
			wc_reduce_stock_levels( $order );
		} finally {
			try {
				if ( $order instanceof \WC_Order ) {
					$order->delete( true );
				}
			} finally {
				foreach ( array_reverse( $before, true ) as $name => $value ) {
					if ( false === $value ) {
						delete_option( $name );
					} else {
						update_option( $name, $value );
					}
				}
			}
		}
	}

	public function test_cleanup_and_current_link_identity_survive_unlink_and_delete(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$gateway = $this->adapter->export_gateway();
		[ $first, $link_id ] = $this->managed_item( $account, 'unlink-me', '10001' );
		$this->build( $account );
		wp_update_post( [ 'ID' => $first->get_id(), 'post_status' => 'draft' ] );
		$removed = $gateway->feed_removed_listing( $account->id(), '10001' );
		$version = (int) $this->closure_row( $account, 'unlink-me' )['offer_version'];
		$this->assertFalse( $removed['tombstone'] );
		$gateway->confirm_feed_closure( $account->id(), 'unlink-me', '10001', $removed['removed_at'] + 1, $version );
		$this->assertFalse( $gateway->feed_removed_listing( $account->id(), '10001' )['tombstone'], 'An unpublished closure cannot be settled.' );
		$this->build( $account );
		$published = $this->closed_at( $account, 'unlink-me' );
		$this->assertGreaterThan( 0, $published );
		$gateway->confirm_feed_closure( $account->id(), 'unlink-me', '10001', $published, $version );
		$this->assertFalse( $gateway->feed_removed_listing( $account->id(), '10001' )['tombstone'], 'A report from the publication second is ambiguous.' );
		$gateway->confirm_feed_closure( $account->id(), 'unlink-me', 'different-listing', $published + 1, $version );
		$this->assertFalse( $gateway->feed_removed_listing( $account->id(), '10001' )['tombstone'], 'An article fallback cannot settle a different known listing.' );
		$gateway->confirm_feed_closure( $account->id(), 'unlink-me', '10001', $published + 1, $version );
		$this->build( $account );
		$this->assertSame( 404, $this->fetch( $account )[0]->get_status(), 'Once settled, the old dated closure cannot keep being served.' );
		$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '10001', 'unlink-me' )['tombstone'] );

		$ledger   = new Wpdb_Task_Ledger( $wpdb, $this->schema->table_name( 'tasks', $wpdb->prefix ), $this->schema->table_name( 'task_items', $wpdb->prefix ) );
		$queue    = new Sync_State_Queue( $wpdb, $this->schema->table_name( 'sync_state', $wpdb->prefix ), $this->schema->table_name( 'accounts', $wpdb->prefix ), $this->adapter->stock_cadence() );
		$links    = $this->links();
		$detacher = ( new Link_Detacher( $links, $queue, $ledger, $this->accounts ) )->with_feed( $this->adapter, $wpdb, new Job_Names( 'feed-test' ) );
		$this->assertSame( 1, $detacher->detach( $account->id(), [ $links->get( $link_id ) ] )['detached'] );
		$this->assertSame( [], $links->get( $link_id )->remote_ids() );
		$this->assertSame( 'unlinked', $gateway->feed_removed_listing( $account->id(), '10001' )['reason'] );

		[ $second, $second_link ] = $this->managed_item( $account, 'delete-me', '10002' );
		$this->build( $account );
		wp_delete_post( $second->get_id(), true );
		$this->assertNull( $links->get( $second_link ) );
		$this->build( $account );
		$this->assertStringContainsString( '<Id>delete-me</Id><DateEnd>', $this->fetch( $account )[1] );

		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$wpdb->update( $table, [ 'closed_at' => time() - 31 * DAY_IN_SECONDS ], [ 'article' => 'delete-me' ] );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->build( $account );
		$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '10002' )['tombstone'] );
		$this->assertSame( 'delete-me', $gateway->feed_removed_listing( $account->id(), '10002' )['article'] );
		$this->assertSame( 'unlink-me', $gateway->feed_removed_listing( $account->id(), '10001' )['article'] );
	}

	/**
	 * @dataProvider order_stores
	 */
	public function test_local_feed_closure_confirmation_matches_both_ids_and_the_published_version( bool $hpos ): void {
		$order_storage = static fn(): string => $hpos ? 'yes' : 'no';
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $order_storage );
		try {
			$this->assertSame( $hpos, \Woodev_Plugin_Compatibility::is_hpos_enabled() );
			$account = $this->account( 'one' );
			$gateway = $this->adapter->export_gateway();
			[ $first ] = $this->managed_item( $account, 'first', '11001' );
			[ $other ] = $this->managed_item( $account, 'other', '11002' );
			$this->build( $account );
			$this->assertNull( $gateway->feed_published_closure( $account->id(), 'first' ) );
			wp_update_post( [ 'ID' => $first->get_id(), 'post_status' => 'draft' ] );
			wp_update_post( [ 'ID' => $other->get_id(), 'post_status' => 'draft' ] );
			$this->assertNull( $gateway->feed_published_closure( $account->id(), 'first' ) );
			$this->build( $account );
			$earlier = $gateway->feed_published_closure( $account->id(), 'first' );
			$this->assertIsArray( $earlier );

			wp_update_post( [ 'ID' => $first->get_id(), 'post_status' => 'publish' ] );
			$this->build( $account );
			$before_failure = $this->fetch( $account )[1];
			wp_update_post( [ 'ID' => $first->get_id(), 'post_status' => 'draft' ] );
			$this->adapter->refuse_closure = true;
			$this->assertSame( 'failed', $this->build( $account ) );
			$this->assertNull( $gateway->feed_published_closure( $account->id(), 'first' ) );
			$unpublished = $this->closure_row( $account, 'first' );
			$gateway->confirm_feed_closure( $account->id(), 'first', '11001', time() + 1, (int) $unpublished['offer_version'] );
			$this->assertSame( $unpublished, $this->closure_row( $account, 'first' ) );
			$this->assertSame( $before_failure, $this->fetch( $account )[1] );
			$this->adapter->refuse_closure = false;
			do_action( 'woodev_feed_test_feed_daily' );
			$this->assertSame( 'complete', $this->build( $account ) );
			$files = $this->files( $account );
			$ready = $files->publication();
			$this->assertArrayHasKey( 'generation', $ready );
			$xml = $this->fetch( $account )[1];
			$first_row = $this->closure_row( $account, 'first' );
			$other_row = $this->closure_row( $account, 'other' );
			$first_closure = $gateway->feed_published_closure( $account->id(), 'first' );
			$other_closure = $gateway->feed_published_closure( $account->id(), 'other' );
			$this->assertSame( [
				'account_id'    => $account->id(),
				'article'       => 'first',
				'listing_id'    => '11001',
				'offer_version' => (int) $first_row['offer_version'],
				'published_at'  => (int) $first_row['closure_published_at'],
			], $first_closure );
			$this->assertIsArray( $other_closure );
			$this->assertNull( $gateway->feed_published_closure( $this->account( 'different' )->id(), 'first' ) );
			$this->assertNull( $gateway->feed_published_closure( $account->id(), 'First' ) );
			$observed_at = max( $first_closure['published_at'], $other_closure['published_at'] ) + 1;
			$this->assertGreaterThan( $earlier['offer_version'], $first_closure['offer_version'] );
			$this->assertStringContainsString( '<closed><Id>first</Id>', $xml );
			$this->assertStringContainsString( '<closed><Id>other</Id>', $xml );

			$gateway->confirm_feed_closure( $account->id(), 'first', '11001', $observed_at );
			$gateway->confirm_feed_closure( $earlier['account_id'], $earlier['article'], $earlier['listing_id'], $observed_at, $earlier['offer_version'] );
			$gateway->confirm_feed_closure( $account->id(), 'first', '11002', $observed_at, $other_closure['offer_version'] );
			$gateway->confirm_feed_closure( $account->id(), ' ', '11002', $observed_at, $other_closure['offer_version'] );
			$this->assertSame( $first_row, $this->closure_row( $account, 'first' ) );
			$this->assertSame( $other_row, $this->closure_row( $account, 'other' ) );
			$this->assertSame( [], $files->read( 'build.json' ) );
			$this->assertSame( $ready, $files->publication() );
			$this->assertSame( $xml, $this->fetch( $account )[1] );

			$this->managed_item( $account, 'active-reuse', '11001' );
			$this->build( $account );
			$this->assertSame( $first_closure['listing_id'], $this->closure_row( $account, 'active-reuse' )['listing_id'] );
			$this->assertSame( $first_closure, $gateway->feed_published_closure( $account->id(), 'first' ) );
			$this->assertNull( $gateway->feed_published_closure( $account->id(), 'active-reuse' ) );
			$xml = $this->fetch( $account )[1];
			$gateway->confirm_feed_closure( $first_closure['account_id'], $first_closure['article'], $first_closure['listing_id'], $observed_at, $first_closure['offer_version'] );
			$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '', 'first' )['tombstone'] );
			$this->assertNull( $gateway->feed_published_closure( $account->id(), 'first' ) );
			$this->assertSame( $other_row, $this->closure_row( $account, 'other' ) );
			$this->assertSame( $xml, $this->fetch( $account )[1] );
			$this->build( $account );
			$this->assertStringNotContainsString( '<Id>first</Id>', $this->fetch( $account )[1] );
			$this->assertStringContainsString( '<Id>other</Id>', $this->fetch( $account )[1] );

			[ $reused ] = $this->managed_item( $account, 'reused', '11002' );
			$this->build( $account );
			wp_update_post( [ 'ID' => $reused->get_id(), 'post_status' => 'draft' ] );
			$this->build( $account );
			$reused_row = $this->closure_row( $account, 'reused' );
			$reused_closure = $gateway->feed_published_closure( $account->id(), 'reused' );
			$this->assertIsArray( $reused_closure );
			$this->assertSame( $other_closure['offer_version'], $reused_closure['offer_version'] );
			$this->assertSame( $other_closure['listing_id'], $reused_closure['listing_id'] );
			$xml = $this->fetch( $account )[1];
			$observed_at = $reused_closure['published_at'] + 1;
			$gateway->confirm_feed_closure( $account->id(), '', '11002', $observed_at, $reused_closure['offer_version'] );
			$this->assertSame( $other_row, $this->closure_row( $account, 'other' ) );
			$this->assertSame( $reused_row, $this->closure_row( $account, 'reused' ) );
			$this->assertSame( [], $files->read( 'build.json' ) );
			$this->assertSame( $xml, $this->fetch( $account )[1] );

			$gateway->confirm_feed_closure( $other_closure['account_id'], $other_closure['article'], $other_closure['listing_id'], $observed_at, $other_closure['offer_version'] );
			$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '', 'other' )['tombstone'] );
			$this->assertSame( $reused_row, $this->closure_row( $account, 'reused' ) );
			$this->assertSame( $xml, $this->fetch( $account )[1] );
			$this->build( $account );
			$this->assertStringNotContainsString( '<Id>other</Id>', $this->fetch( $account )[1] );
			$this->assertStringContainsString( '<Id>reused</Id>', $this->fetch( $account )[1] );
		} finally {
			remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $order_storage );
		}
	}

	public function test_closure_confirmation_does_not_cross_a_transactional_detach(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$gateway = $this->adapter->export_gateway();
		[ $product, $link_id ] = $this->managed_item( $account, 'retire-me', '11003' );
		$this->build( $account );
		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'draft' ] );
		$this->build( $account );
		$xml = $this->fetch( $account )[1];
		$before = $this->closure_row( $account, 'retire-me' );
		$observed_at = (int) $before['closure_published_at'] + 1;
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$ids_table = $this->schema->table_name( 'link_ids', $wpdb->prefix );
		$store = new Feed_Item_Store( $wpdb, $table );
		$detach = static function ( string $sql ) use ( $store, $table, $link_id, $ids_table ): string {
			if ( 0 === strpos( $sql, "UPDATE `{$table}` AS candidate" ) ) {
				$store->disconnect( $link_id, $ids_table, 'card_ref', 'unlinked' );
			}
			return $sql;
		};
		add_filter( 'query', $detach );
		try {
			$gateway->confirm_feed_closure( $account->id(), 'retire-me', '11003', $observed_at, (int) $before['offer_version'] );
		} finally {
			remove_filter( 'query', $detach );
		}
		$detached = $this->closure_row( $account, 'retire-me' );
		$this->assertNull( $gateway->feed_published_closure( $account->id(), 'retire-me' ) );
		$this->assertSame( 'unlinked', $detached['removed_reason'] );
		$this->assertSame( $before['item'], $detached['item'] );
		$this->assertSame( $before['closed_at'], $detached['closed_at'] );
		$version = (int) $detached['offer_version'];
		$this->assertGreaterThan( (int) $before['offer_version'], $version );

		$gateway->confirm_feed_closure( $account->id(), 'retire-me', '11003', $observed_at, $version );
		$this->assertSame( $detached, $this->closure_row( $account, 'retire-me' ) );
		$this->assertSame( $xml, $this->fetch( $account )[1] );

		do_action( 'woodev_feed_test_feed_daily' );
		$this->build( $account );
		$republished = $this->closure_row( $account, 'retire-me' );
		$this->assertSame( $before['closed_at'], $republished['closed_at'] );
		$closure = $gateway->feed_published_closure( $account->id(), 'retire-me' );
		$this->assertIsArray( $closure );
		$this->assertSame( $version, $closure['offer_version'] );
		$gateway->confirm_feed_closure( $closure['account_id'], $closure['article'], '', $closure['published_at'] + 1, $closure['offer_version'] );
		$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '11003' )['tombstone'] );
	}

	public function test_returns_under_the_same_article_after_snapshot_cleanup(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		[ $product ] = $this->managed_item( $account, 'kept-id', '11000' );
		$this->build( $account );
		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'draft' ] );
		$this->build( $account );
		$gateway = $this->adapter->export_gateway();
		$row = $this->closure_row( $account, 'kept-id' );
		$gateway->confirm_feed_closure( $account->id(), 'kept-id', '', (int) $row['closed_at'] + 1, (int) $row['offer_version'] );
		$this->build( $account );
		$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '11000' )['tombstone'] );

		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'publish', 'post_title' => 'invalid snapshot' ] );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account, true ) );
		$this->assertTrue( $gateway->feed_removed_listing( $account->id(), '11000' )['tombstone'] );
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( "SELECT return_error FROM {$table} WHERE account_id = %d AND article = 'kept-id'", $account->id() ) ) );

		wp_update_post( [ 'ID' => $product->get_id(), 'post_title' => 'fresh snapshot' ] );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account, true ) );
		$this->assertSame( '<catalogue><item price="17.25">fresh snapshot</item></catalogue>', $this->fetch( $account )[1] );
		$this->assertNull( $gateway->feed_removed_listing( $account->id(), '11000', 'kept-id' ) );
	}

	private function closed_at( Account $account, string $article ): int {
		global $wpdb;
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT closed_at FROM {$table} WHERE account_id = %d AND article = %s", $account->id(), $article ) );
	}

	private function closure_row( Account $account, string $article ): array {
		global $wpdb;
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id = %d AND article = %s', $table, $account->id(), $article ), ARRAY_A );
	}

	public function test_removed_snapshots_and_tombstones_ignore_refresh_writes_and_errors(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		[ $product, $link_id ] = $this->managed_item( $account, 'withdrawn', '11000' );
		$category = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		wp_set_object_terms( $product->get_id(), $category, 'product_cat' );
		$this->build( $account );
		wp_update_post( [ 'ID' => $product->get_id(), 'post_title' => 'invalid snapshot' ] );
		$this->refresh( $account );
		$this->assertSame( 'feed_rebuild_failed', $this->links()->last_error( $link_id )['code'] );

		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$store = new Feed_Item_Store( $wpdb, $table( 'feed_items' ) );
		$reader = new Site_Products_Reader( $wpdb, $table( 'links' ), $table( 'sync_state' ), null, $store );
		$filter = new Site_Products_Filter( $account->id(), '', 0, true );
		$this->assertSame( [ $product->get_id() ], $reader->page( $filter, 1, 25 )['ids'] );

		$this->accounts->update_settings( $account->id(), static fn( array $settings ): array => [ 'feed_excluded_categories' => [ $category ] ] + $settings );
		$gateway = $this->adapter->export_gateway();
		$gateway->feed_categories_changed( $account->id() );
		$this->build( $account );
		$this->assertSame( 'category_excluded', $gateway->feed_removed_listing( $account->id(), '11000' )['reason'] );
		$builds = $gateway->builds;

		foreach ( [ false, true ] as $tombstone ) {
			if ( $tombstone ) {
				$row = $this->closure_row( $account, 'withdrawn' );
				$gateway->confirm_feed_closure( $account->id(), 'withdrawn', '', (int) $row['closed_at'] + 1, (int) $row['offer_version'] );
				$this->build( $account );
			}
			$this->assertSame( $tombstone, $gateway->feed_removed_listing( $account->id(), '11000' )['tombstone'] );
			$before = $this->stored_item( $account, $link_id );
			$store->refresh( $account->id(), (int) $before['id'], $link_id, 'withdrawn', '{"text":"late update"}', '30.00', 'Late refresh failure.' );
			wp_update_post( [ 'ID' => $product->get_id(), 'post_title' => 'Edited while removed ' . (int) $tombstone ] );
			$this->refresh( $account );

			$this->assertSame( $before, $this->stored_item( $account, $link_id ) );
			$this->assertSame( $builds, $gateway->builds );
			$this->assertSame( [], $store->errors( [ $link_id => 'withdrawn' ] ) );
			$this->assertSame( [], $reader->page( $filter, 1, 25 )['ids'] );
			$this->assertSame( [], $this->pending( $account ) );
		}
	}

	public function test_settling_a_headerless_file_removes_both_files(): void {
		$this->adapter->headerless = true;
		$account = $this->account( 'one' );
		[ $product ] = $this->managed_item( $account, 'headerless', '11241' );
		$this->build( $account );
		wp_trash_post( $product->get_id() );
		$this->build( $account );
		$row = $this->closure_row( $account, 'headerless' );
		$this->adapter->export_gateway()->confirm_feed_closure( $account->id(), '', '11241', (int) $row['closed_at'] + 1, (int) $row['offer_version'] );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( 404, $this->fetch( $account )[0]->get_status() );
		$this->assertFileDoesNotExist( $this->files( $account )->path( 'building' ) );
	}

	public function test_category_exclusions_show_the_withdrawal_notice_in_admin(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$account  = $this->account( 'one' );
		$category = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		[ $product ] = $this->managed_item( $account, 'notice', '11009' );
		$this->build( $account );
		wp_set_object_terms( $product->get_id(), [ $category ], 'product_cat' );

		$user = get_current_user_id();
		$screen = $GLOBALS['current_screen'] ?? null;
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'product' );
		try {
			$this->accounts->update_settings( $account->id(), static fn( array $settings ): array => [ 'feed_excluded_categories' => [ $category ] ] + $settings );
			$this->adapter->export_gateway()->feed_categories_changed( $account->id() );
			$this->assertStringContainsString( 'уйдут в архив', $this->admin_notice() );
			$this->build( $account );
			wp_remove_object_terms( $product->get_id(), [ $category ], 'product_cat' );
			$this->build( $account );
			wp_add_object_terms( $product->get_id(), [ $category ], 'product_cat' );
			$this->assertStringContainsString( 'уйдут в архив', $this->admin_notice() );
			$this->assertSame( 'category_excluded', $this->status( $account )['pending_closures'][0]['removed_reason'] );
		} finally {
			$GLOBALS['current_screen'] = $screen;
			wp_set_current_user( $user );
		}
	}

	private function admin_notice(): string {
		ob_start();
		try {
			do_action( 'admin_notices' );
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_feed_detach_copy_keeps_custom_warnings_and_legacy_scope(): void {
		$this->assertStringContainsString( 'уйдёт в архив', Detach_Warning_Text::own( $this->adapter ) );
		$this->adapter->custom_detach_warning = '  Custom listing warning.  ';
		$this->assertSame( 'Custom listing warning.', Detach_Warning_Text::own( $this->adapter ) );
		$this->assertSame(
			'Сайт забудет карточку: товар можно будет выгрузить заново или связать с другой карточкой. Карточка на маркетплейсе не меняется. Legacy warning.',
			Detach_Warning_Text::table_scope( 'Legacy warning.', false )
		);
		$this->assertSame( 'Сайт забудет карточки всех товаров по фильтру. Карточки на Авито не меняются.', Site_Products_Run_Line::effect( Site_Products_Bulk::DETACH, 'Авито' ) );
		$this->assertSame( 'Сайт забудет карточки всех товаров по фильтру.', Site_Products_Run_Line::effect( Site_Products_Bulk::DETACH, 'Авито', true ) );
	}

	public function test_permanent_deletion_retains_a_link_claimed_after_the_initial_read(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		[ $product, $link_id ] = $this->managed_item( $account, 'in-flight', '11010' );
		$this->build( $account );
		$table = $this->schema->table_name( 'links', $wpdb->prefix );
		$wpdb->update( $table, [ 'card_state' => Link_Record::STATE_QUEUED ], [ 'link_id' => $link_id ] );
		$claimed = false;
		$claim_before_lock = static function ( string $sql ) use ( $wpdb, $table, $link_id, &$claimed ): string {
			if ( ! $claimed && false !== strpos( $sql, 'SELECT link_id, account_id, card_state' ) && false !== strpos( $sql, 'FOR UPDATE' ) ) {
				$claimed = true;
				$wpdb->update( $table, [ 'card_state' => Link_Record::STATE_SUBMITTED ], [ 'link_id' => $link_id ] );
			}
			return $sql;
		};
		add_filter( 'query', $claim_before_lock );
		try {
			wp_delete_post( $product->get_id(), true );
		} finally {
			remove_filter( 'query', $claim_before_lock );
		}
		$this->assertTrue( $claimed );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->links()->get( $link_id )->card_state() );
		$this->build( $account );
		$this->assertStringContainsString( '<Id>in-flight</Id><DateEnd>', $this->fetch( $account )[1] );
	}

	public function test_variation_follows_its_status_and_its_parent_category_and_status(): void {
		$account  = $this->account( 'one' );
		$category = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		$parent   = new \WC_Product_Variable();
		$parent->set_name( 'parent' );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_status( 'publish' );
		$variation->set_regular_price( '17.25' );
		$variation->save();
		$id = $this->submit_position( $account, $variation, 'variation', '11200' );
		$this->build( $account );
		$active = $this->fetch( $account )[1];
		$this->assertStringContainsString( '<item ', $active );

		wp_update_post( [ 'ID' => $variation->get_id(), 'post_status' => 'private' ] );
		$this->build( $account );
		$closed = $this->fetch( $account )[1];
		$this->assertStringContainsString( '<Id>variation</Id><DateEnd>', $closed );
		wp_update_post( [ 'ID' => $variation->get_id(), 'post_status' => 'publish' ] );
		$this->build( $account );
		$this->assertSame( $active, $this->fetch( $account )[1] );

		wp_update_post( [ 'ID' => $parent->get_id(), 'post_status' => 'draft' ] );
		$this->build( $account );
		$this->assertSame( $closed, $this->fetch( $account )[1] );
		wp_update_post( [ 'ID' => $parent->get_id(), 'post_status' => 'publish' ] );
		$this->build( $account );
		$this->assertSame( $active, $this->fetch( $account )[1] );

		wp_add_object_terms( $parent->get_id(), [ $category ], 'product_cat' );
		$this->accounts->update_settings( $account->id(), static fn( array $settings ): array => [ 'feed_excluded_categories' => [ $category ] ] + $settings );
		$this->adapter->export_gateway()->feed_categories_changed( $account->id() );
		$this->build( $account );
		$this->assertSame( $closed, $this->fetch( $account )[1] );

		$this->accounts->update_settings( $account->id(), static fn( array $settings ): array => [ 'feed_excluded_categories' => [] ] + $settings );
		$this->adapter->export_gateway()->feed_categories_changed( $account->id() );
		$this->build( $account );
		$this->assertStringContainsString( '>parent</item>', $this->fetch( $account )[1] );
		$this->assertSame( 'variation', $this->stored_item( $account, $id )['article'] );
	}

	private function managed_item( Account $account, string $article, string $listing ): array {
		$product = new \WC_Product_Simple();
		$product->set_name( $article );
		$product->set_sku( $article . '-' . wp_generate_uuid4() );
		$product->set_regular_price( '17.25' );
		$product->set_status( 'publish' );
		$product->save();
		return [ $product, $this->submit_position( $account, $product, $article, $listing ) ];
	}

	private function submit_position( Account $account, \WC_Product $product, string $article, string $listing, string $price = '17.25' ): int {
		$links = $this->links();
		$listing_key = $this->adapter instanceof Local_Feed_Publication ? $this->adapter->feed_listing_id_name() : 'card_ref';
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $product->get_id(), $product->get_parent_id(), $article, [ 'card_state' => Link_Record::STATE_CREATED, 'remote_ids' => [ $listing_key => $listing ] ] ) ) );
		$link_id = (int) $links->find( $account->id(), $product->get_id() )->link_id();
		$gateway = $this->adapter->export_gateway();
		$gateway->receive_export_claim( $account, static function (): void {} );
		$gateway->submit( $account, [ $link_id => [ 'article' => $article, 'item' => [ 'id' => $article, 'text' => $article ], 'price' => $price ] ], 'export_batch' );

		return $link_id;
	}

	public function test_shared_rest_filter_leaves_other_responses_and_filter_values_alone(): void {
		$request  = new \WP_REST_Request( 'GET', '/unrelated/v1/test' );
		$response = new \WP_HTTP_Response( 'unrelated' );
		$this->assertFalse( apply_filters( 'rest_pre_serve_request', false, $response, $request, $this->server ) );

		$address = new Feed_Address( 'feed-test', $this->storage(), $this->accounts, $this->adapter, static function (): void {} );
		$this->assertNull( $address->serve( null, $response, $request, $this->server ) );
	}

	public function test_interruption_and_item_changes_retain_the_previous_complete_file(): void {
		$account = $this->account( 'one' );
		$this->submit( $account, 1, 1 );
		$this->build( $account );
		$old = $this->fetch( $account )[1];

		$this->submit( $account, 2, 6500 );
		$this->build( $account );
		$this->assertSame( $old, $this->fetch( $account )[1] );
		$this->assertCount( 1, $this->pending( $account ) );
		$this->assertSame( [], $this->pending( $account, true ) );
		$checkpoint = $this->files( $account )->read( 'build.json' );
		$this->assertGreaterThan( 0, $checkpoint['cursor'] );
		$this->adapter->export_gateway()->confirm_feed_closure( $account->id(), 'unknown', '', time(), 1 );
		$this->assertSame( $checkpoint, $this->files( $account )->read( 'build.json' ) );

		// Simulate a process killed after a partial append and before writing its checkpoint.
		file_put_contents( $this->files( $account )->path( 'building' ), '<torn', FILE_APPEND );
		$this->build( $account );
		$body = $this->fetch( $account )[1];
		$this->assertSame( 6500, substr_count( $body, '<item ' ) );
		$this->assertStringNotContainsString( '<torn', $body );

		$this->submit( $account, 6501, 6501 );
		$this->build( $account );
		$this->submit( $account, 1, 1, 'updated' );
		$this->assertSame( $body, $this->fetch( $account )[1] );
		$this->build( $account );
		$this->build( $account );

		$new = $this->fetch( $account )[1];
		$this->assertSame( 6501, substr_count( $new, '<item ' ) );
		$this->assertSame( 1, substr_count( $new, '>updated</item>' ) );
	}

	public function test_a_limit_failure_keeps_the_file_and_reports_the_error(): void {
		$account = $this->account( 'one' );
		$this->submit( $account, 1, 1 );
		$this->build( $account );
		$old = $this->fetch( $account )[1];

		$this->submit( $account, 2, 2 );
		$this->adapter->limit = 1;
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertSame( [], $this->pending( $account, true ) );

		$this->assertSame( $old, $this->fetch( $account )[1] );
		$this->assertStringContainsString( 'item limit', $this->status( $account )['error'] );
		$this->adapter->limit      = 50_000;
		$this->adapter->byte_limit = strlen( $old ) + strlen( '<item price="17.25">test</item>' ) - 1;
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertStringContainsString( 'byte limit', $this->status( $account )['error'] );
		$this->assertSame( $old, $this->fetch( $account )[1] );

		$this->adapter->byte_limit = 500_000_000;
		$this->licensed            = false;
		do_action( 'woodev_feed_test_feed_daily' );
		$this->build( $account );
		$this->assertSame( $old, $this->fetch( $account )[1] );

		$this->licensed = true;
		$this->advance_backoff( $account );
		$this->build( $account );
		$this->assertSame( 2, substr_count( $this->fetch( $account )[1], '<item ' ) );
		$this->assertSame( '', $this->status( $account )['error'] );
	}

	public function test_transient_failures_retry_and_keep_the_previous_publication(): void {
		$account = $this->account( 'one' );
		$this->submit( $account, 1, 1 );
		$this->build( $account );
		$old = $this->fetch( $account )[1];

		$this->submit( $account, 2, 6500 );
		$this->build( $account );
		$checkpoint = $this->files( $account )->read( 'build.json' );
		$this->adapter->temporary_tail_failure = true;
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertSame( $old, $this->fetch( $account )[1] );
		$state = $this->files( $account )->read( 'build.json' );
		$this->assertSame( $checkpoint['cursor'], $state['cursor'] );
		$this->assertSame( $checkpoint['bytes'], $state['bytes'] );
		$this->assertSame( 1, $state['retry'] );
		$this->assertGreaterThan( time(), $state['due'] );
		$this->assertCount( 1, $this->pending( $account ) );

		$this->adapter->temporary_tail_failure = false;
		$this->advance_backoff( $account );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( 6500, substr_count( $this->fetch( $account )[1], '<item ' ) );
		$this->assertSame( '', $this->status( $account )['error'] );

		$this->submit( $account, 6501, 6501 );
		$this->build( $account );
		$this->adapter->temporary_tail_failure = true;
		foreach ( [ 1, 2, 3 ] as $attempt ) {
			$this->assertSame( 'failed', $this->build( $account ) );
			$this->assertSame( $attempt, $this->files( $account )->read( 'build.json' )['retry'] );
			$this->advance_backoff( $account );
		}
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertSame( [], $this->pending( $account, true ) );
		$this->assertStringContainsString( 'Temporary storage failure', $this->status( $account )['error'] );
	}

	public function test_a_malformed_product_fails_its_own_link_and_valid_products_are_submitted(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$links   = new Wpdb_Link_Store( $wpdb, $this->schema->table_name( 'links', $wpdb->prefix ), $this->schema->table_name( 'link_ids', $wpdb->prefix ) );
		$ids     = [];
		foreach ( [ 'valid', 'invalid price', 'invalid snapshot' ] as $name ) {
			$product = new \WC_Product_Simple();
			$product->set_name( $name );
			$product->set_sku( sanitize_title( $name ) );
			$product->set_regular_price( 'invalid price' === $name ? '' : '17.25' );
			$product->save();
			$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $product->get_id(), 0, $product->get_sku(), [ 'card_state' => Link_Record::STATE_QUEUED ] ) ) );
			$ids[] = (int) $wpdb->insert_id;
		}

		do_action( 'woodev_feed_test_export_batch', $account->id(), $ids, 0 );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $links->get( $ids[0] )->card_state() );
		foreach ( array_slice( $ids, 1 ) as $id ) {
			$this->assertSame( Link_Record::STATE_FAILED, $links->get( $id )->card_state() );
		}
		$this->build( $account );
		$this->assertStringContainsString( '>valid</item>', $this->fetch( $account )[1] );
		$this->assertSame( 1, substr_count( $this->fetch( $account )[1], '<item ' ) );
	}

	public function test_refresh_coalesces_content_and_price_and_preserves_a_bad_item(): void {
		$account = $this->account( 'one' );
		$product = new \WC_Product_Simple();
		$link_id = $this->manage( $account, $product, 'first' );
		$links   = $this->links();
		$gateway = $this->adapter->export_gateway();
		$this->assertSame( 1, $gateway->builds );

		$product->set_name( 'new name' );
		$product->set_regular_price( '42.75' );
		$product->set_price( '42.75' );
		$product->save();
		update_post_meta( $product->get_id(), '_af2b_test_value', 'new value' );
		$this->assertCount( 1, $this->pending_refreshes( $account ) );

		$claim = $this->accounts->claim( $account->id(), 60 );
		$this->assertNotNull( $claim );
		$this->refresh( $account );
		$this->assertSame( 1, $gateway->builds, 'A refresh waits for an ongoing export.' );
		$this->accounts->release_claim( $account->id(), $claim );
		$this->refresh( $account );

		$this->assertSame( 2, $gateway->builds );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );
		$this->assertSame( 2, $gateway->builds, 'Assembly only reads stored items.' );
		$this->assertStringContainsString( 'price="42.75">new name', $this->fetch( $account )[1] );
		$predecessor = $this->stored_item( $account, $link_id );
		$published   = $this->fetch( $account )[1];

		$product->set_name( 'invalid snapshot' );
		$product->set_regular_price( '51.25' );
		$product->set_price( '51.25' );
		$product->save();
		$this->refresh( $account );
		$after = $this->stored_item( $account, $link_id );
		$this->assertSame( array_replace( $predecessor, [ 'price' => '51.25' ] ), $after );
		$this->assertSame( $published, $this->fetch( $account )[1] );
		$this->assertSame( 3, $gateway->builds );
		$this->assertSame( 'feed_rebuild_failed', $links->last_error( $link_id )['code'] );
		$this->assertStringContainsString( 'snapshot is invalid', $links->last_error( $link_id )['text'] );
		$links->record_blocked( $link_id, 'remote_failure', 'A separate publication error.' );
		$this->assertStringContainsString( 'snapshot is invalid', $links->last_error( $link_id )['text'] );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $links->get( $link_id )->card_state() );
		$this->build( $account );
		$this->assertStringContainsString( 'price="51.25">new name', $this->fetch( $account )[1] );

		$product->set_name( 'recovered' );
		$product->save();
		$this->refresh( $account );
		$this->assertSame( 'A separate publication error.', $links->last_error( $link_id )['text'] );
		$this->build( $account );
		$this->assertStringContainsString( 'price="51.25">recovered', $this->fetch( $account )[1] );
	}

	public function test_each_parent_mapping_profile_defaults_and_link_source_refreshes_once(): void {
		global $wpdb;

		$account   = $this->account( 'one' );
		$other     = $this->account( 'two' );
		$gateway   = $this->adapter->export_gateway();
		$parent    = new \WC_Product_Variable();
		$parent->set_name( 'Parent' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$link_id = $this->manage( $account, $variation, 'variation' );
		$this->manage( $other, new \WC_Product_Simple(), 'other' );
		$builds = $gateway->builds;

		$parent->set_description( 'an inherited edit' );
		$parent->save();
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds );
		$this->assertSame( [], $this->pending_refreshes( $other ) );

		$profiles = new Wpdb_Profile_Store( $wpdb, $this->schema->table_name( 'profiles', $wpdb->prefix ), Wpdb_Profile_Store::price_changed_action( $this->adapter->id() ) );
		$mappings = new Wpdb_Mapping_Store( $wpdb, $this->schema->table_name( 'mappings', $wpdb->prefix ), $this->schema->table_name( 'mapping_terms', $wpdb->prefix ) );
		$profile  = $profiles->create( 'Profile', [] );
		$mapping  = $mappings->create( 'Mapping', null, [], $profile, [] );
		$term     = self::factory()->term->create( [ 'taxonomy' => 'product_cat' ] );
		wp_set_object_terms( $parent->get_id(), $term, 'product_cat' );
		$mappings->replace_terms( $mapping, [ $term ] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'Parent and category events coalesce.' );
		$this->refresh( $other );
		$this->assertSame( $builds, $gateway->builds );

		$mappings->replace_terms( $mapping, [] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'Removing a binding refreshes a product that used it.' );
		$mappings->replace_terms( $mapping, [ $term ] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'Adding a binding refreshes the product without a parent edit.' );

		$mappings->update( $mapping, 'Changed mapping', [ 'id' => 73 ], $profile, [] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds );
		$profiles->update( $profile, 'Changed profile', [ 'example' => 'profile value' ] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds );

		update_option( Effective_Settings::option_name( $this->adapter->id() ), [ Effective_Settings::EXTRA_KEY => [ 'example' => 'default' ] ] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'Defaults independently trigger refresh.' );
		do_action( 'woodev_feed_test_account_price_rules_changed', $account->id() );
		do_action( 'woodev_feed_test_account_price_rules_changed', $account->id() );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'Repeat account price events coalesce.' );

		$this->links()->update_settings( $link_id, [ 'is_oversize' => true ] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'Per-product settings independently trigger refresh.' );
		$this->links()->set_price_override( $link_id, [ 'price' => [ 'kind' => 'percent', 'value' => 100 ] ] );
		$this->refresh( $account );
		$this->assertSame( ++$builds, $gateway->builds, 'A price override independently triggers refresh.' );
		$this->assertSame( [], $this->pending_refreshes( $account ) );
		$this->build( $account );
		$this->assertStringContainsString( 'price="34.50"', $this->fetch( $account )[1] );
	}

	public function test_stored_price_matches_the_api_intent_after_a_price_only_edit(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$this->accounts->update_fields( $account->id(), [ 'price_direction' => Wpdb_Account_Store::PRICE_TO_MARKETPLACE ] );
		$product = new \WC_Product_Simple();
		$link_id = $this->manage( $account, $product, 'price-only' );
		$links   = $this->links();
		$links->set_state( $link_id, Link_Record::STATE_CREATED );
		$links->update_settings( $link_id, [ 'sync_price' => true ] );
		$links->set_price_override( $link_id, [ 'price' => [ 'kind' => 'percent', 'value' => 15 ] ] );
		$this->assertTrue( $links->get( $link_id )->sync_price() );
		$this->assertSame( Link_Record::STATE_CREATED, $links->get( $link_id )->card_state() );
		$this->refresh( $account );
		$this->build( $account );
		$before = $this->stored_item( $account, $link_id );
		$builds = $this->adapter->export_gateway()->builds;

		$product->set_regular_price( '42.75' );
		$product->set_price( '42.75' );
		$product->save();
		$this->refresh( $account );

		$payload = $wpdb->get_var( $wpdb->prepare( 'SELECT pending_payload FROM %i WHERE account_id = %d AND link_id = %d AND kind = %s', $this->schema->table_name( 'sync_state', $wpdb->prefix ), $account->id(), $link_id, 'price' ) );
		$this->assertIsString( $payload, implode( "\n", $this->flow_errors ) );
		$api_price = json_decode( $payload, true, 512, JSON_THROW_ON_ERROR )['price'];
		$this->assertSame( '49.16', $api_price );
		$this->assertSame( array_replace( $before, [ 'price' => $api_price ] ), $this->stored_item( $account, $link_id ) );
		$this->assertSame( $builds + 1, $this->adapter->export_gateway()->builds );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );
		$this->assertStringContainsString( 'price="49.16">price-only', $this->fetch( $account )[1] );

		$before = $this->stored_item( $account, $link_id );
		update_option( 'woocommerce_currency', 'USD' );
		$product->set_regular_price( '60.00' );
		$product->set_price( '60.00' );
		$product->save();
		$this->refresh( $account );

		$this->assertSame( $before, $this->stored_item( $account, $link_id ) );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertStringContainsString( 'Курс валюты', $links->last_error( $link_id )['text'] );
		$this->assertStringContainsString( 'price="49.16">price-only', $this->fetch( $account )[1] );
	}

	public function test_destination_ceiling_reaches_the_feed_and_price_sender(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$this->accounts->update_fields( $account->id(), [ 'price_direction' => Wpdb_Account_Store::PRICE_TO_MARKETPLACE ] );
		$this->accounts->update_settings(
			$account->id(),
			static fn( array $settings ): array => [
				'price_rule' => [ 'markup_kind' => 'percent', 'markup' => '20', 'rounding' => 'to_1' ],
			] + $settings
		);
		$account = $this->accounts->get( $account->id() );
		$product = new \WC_Product_Simple();
		$link_id = $this->manage( $account, $product, 'whole-price', '1234.50' );
		$this->assertSame( '1482.00', $this->stored_item( $account, $link_id )['price'] );
		$this->assertStringContainsString( 'price="1482.00">whole-price', $this->fetch( $account )[1] );

		$links = $this->links();
		$links->set_state( $link_id, Link_Record::STATE_CREATED );
		$links->update_settings( $link_id, [ 'sync_price' => true ] );
		$product->set_regular_price( '1233.50' );
		$product->set_price( '1233.50' );
		$product->save();
		$this->refresh( $account );
		$this->assertSame( '1481.00', $this->stored_item( $account, $link_id )['price'] );

		$product->set_regular_price( '1234.50' );
		$product->set_price( '1234.50' );
		$product->save();
		$this->refresh( $account );
		$this->assertSame( '1482.00', $this->stored_item( $account, $link_id )['price'] );

		do_action( 'woodev_feed_test_flush_sync', $account->id() );
		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$sync = $wpdb->prepare( 'SELECT sent_payload, pending_rev, sent_rev FROM %i WHERE account_id = %d AND link_id = %d AND kind = %s', $table( 'sync_state' ), $account->id(), $link_id, 'price' );
		$sent = $wpdb->get_row( $sync, ARRAY_A );
		$this->assertIsArray( $sent );
		$this->assertIsString( $sent['sent_payload'], implode( "\n", $this->flow_errors ) );
		$this->assertSame( '1482.00', json_decode( $sent['sent_payload'], true, 512, JSON_THROW_ON_ERROR )['price'] );

		$context_builder = new \ReflectionMethod( Site_Products_Module::class, 'export_contexts' );
		if ( PHP_VERSION_ID < 80100 ) {
			$context_builder->setAccessible( true );
		}
		$ledger   = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		$contexts = $context_builder->invoke( null, $this->adapter, $wpdb, $links, $ledger, $table );
		$link     = $links->get( $link_id );
		$remote   = new Price_Pair( Money::from_string( '1482', 'RUB' ) );

		// The upload observer compares the read-back with the computed pair before recording an intent.
		if ( ! $contexts->price_pair( $account, $product, $link )->equals( $remote ) ) {
			$store = new Sync_State_Store( $wpdb, $table( 'sync_state' ) );
			( new Price_Intents( $this->accounts, 'feed-test', $links, $contexts, $store, static function (): void {} ) )->record_for_link( $account, $link, $product );
		}
		$this->assertTrue( $contexts->price_pair( $account, $product, $link )->equals( $remote ) );
		$this->assertSame( $sent, $wpdb->get_row( $sync, ARRAY_A ) );
		do_action( 'woodev_feed_test_flush_sync', $account->id() );

		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'draft' ] );
		$this->build( $account );
		$gateway = $this->adapter->export_gateway();
		$row = $this->closure_row( $account, 'whole-price' );
		$gateway->confirm_feed_closure( $account->id(), 'whole-price', '', (int) $row['closed_at'] + 1, (int) $row['offer_version'] );
		$this->build( $account );
		$product = wc_get_product( $product->get_id() );
		$product->set_status( 'publish' );
		$product->set_regular_price( '1234.51' );
		$product->set_price( '1234.51' );
		$product->save();
		$this->build( $account );
		$this->assertSame( '1482.00', $this->stored_item( $account, $link_id )['price'] );
		$this->assertStringContainsString( 'price="1482.00">whole-price', $this->fetch( $account )[1] );
	}

	public function test_import_report_completion_signals_without_changed_rows(): void {
		$first   = $this->account( 'first' )->id();
		$second  = $this->account( 'second' )->id();
		$gateway = $this->adapter->export_gateway();
		$signals = [];
		add_action(
			( new Export_Scheduler( new Job_Names( 'feed-test' ) ) )->results_arrived_hook(),
			static function ( int $account_id ) use ( &$signals ): void {
				$signals[] = $account_id;
			}
		);

		$this->assertFalse( $gateway->observe_import_report( $first, 'A', 1, 'processing' ) );
		$this->assertSame( [], $signals );
		$this->assertTrue( $gateway->observe_import_report( $first, 'A', 1, 'success' ) );
		$this->assertTrue( $gateway->observe_import_report( $first, 'A', 1, 'success' ) );
		$this->assertFalse( $gateway->observe_import_report( $first, 'A', 1, 'processing' ) );
		$this->assertFalse( $gateway->observe_import_report( $first, 'A', 2, 'success' ), 'The same id cannot change its order.' );
		$this->assertFalse( $gateway->observe_import_report( $first, 'different-id', 1, 'success' ), 'Different reports need different orders.' );
		$this->assertSame( [ $first ], $signals );

		$this->assertFalse( $gateway->observe_import_report( $first, 'C', 3, 'processing' ) );
		$this->assertFalse( $gateway->observe_import_report( $first, 'B', 2, 'success' ) );
		$this->assertFalse( $gateway->observe_import_report( $first, 'C', 3, 'error' ) );
		$this->assertFalse( $gateway->observe_import_report( $first, 'C', 3, 'success' ), 'Terminal error is final.' );
		$this->assertTrue( $gateway->observe_import_report( $second, 'A', 1, 'success' ) );
		$this->assertTrue( $gateway->observe_import_report( $first, 'D', 4, 'success' ), 'A successful report can be first seen terminal.' );
		$this->assertSame( [ $first, $second, $first ], $signals );
		$this->assertFalse( $gateway->observe_import_report( 99999, 'A', 1, 'success' ) );
	}

	public function test_price_reconciliation_queues_one_correction_per_corroborating_report(): void {
		[ $account, $link_id ] = $this->settled_reconciliation_offer();
		$id      = $account->id();
		$other   = $this->account( 'other' )->id();
		$gateway = $this->adapter->export_gateway();
		$prices  = $gateway->price_reconciliation();

		$this->assertFalse( $gateway->observe_import_report( $id, 'A', 1, 'processing' ) );
		$this->assertNull( $prices->target( $id, $link_id, 'whole-price', 'A', 1 ) );
		$this->assertTrue( $gateway->observe_import_report( $id, 'A', 1, 'success' ) );
		$this->assertNull( $prices->target( $other, $link_id, 'whole-price', 'A', 1 ) );
		$this->assertNull( $prices->target( $id, $link_id, 'WHOLE-PRICE', 'A', 1 ) );
		$target = $prices->target( $id, $link_id, 'whole-price', 'A', 1 );
		$this->assertNotNull( $target );
		$this->assertSame( '741', $target['card_id'] );
		$this->assertSame( '1482.00', $target['payload']['price'] );
		$this->assertSame( $gateway->feed_first_served_at( $id, 'whole-price' ), $target['first_served_at'] );

		// Adapter fixture: correlate the report first, then compare the selling price in the cabinet currency.
		$expected = Money::from_string( $target['payload']['price'], $target['payload']['currency_code'] );
		$observe  = static function ( string $actual ) use ( $expected, $prices, $target ): bool {
			$read_back = Money::from_string( $actual, 'RUB' );
			return $read_back->minor() !== $expected->minor() && $prices->queue( $target );
		};
		$this->assertFalse( $observe( '1482' ) );
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertSame( [], $this->reconciliation_pushes );

		// Two callers captured this target. Let the competing caller queue while the first is at its UPDATE.
		$joined = false;
		$race   = function ( string $sql ) use ( &$joined, $observe ): string {
			if ( ! $joined && false !== strpos( $sql, 'SET s.sent_payload = NULL, s.price_report_order' ) ) {
				$joined = true;
				$this->assertTrue( $observe( '1483' ) );
			}
			return $sql;
		};
		add_filter( 'query', $race );
		try {
			$this->assertFalse( $observe( '1483' ) );
		} finally {
			remove_filter( 'query', $race );
		}
		$this->assertTrue( $joined );

		// The existing sender still observes the write gate.
		$this->allow_next_reconciliation_send( $id, $link_id );
		$this->writes_allowed = false;
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertSame( [], $this->reconciliation_pushes );
		$this->writes_allowed = true;
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertSame( [ [ $id, $link_id, '1482.00' ] ], $this->reconciliation_pushes );
		$this->assertFalse( $observe( '1483' ), 'The spent cause survives a successful send.' );
		$this->assertTrue( $gateway->observe_import_report( $id, 'A', 1, 'success' ) );
		$this->assertNull( $prices->target( $id, $link_id, 'whole-price', 'A', 1 ) );
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertCount( 1, $this->reconciliation_pushes );

		$this->assertTrue( $gateway->observe_import_report( $id, 'B', 2, 'success' ) );
		$this->assertFalse( $gateway->observe_import_report( $id, 'A', 1, 'success' ) );
		$later = $prices->target( $id, $link_id, 'whole-price', 'B', 2 );
		$this->assertNotNull( $later );
		$this->assertTrue( $prices->queue( $later ), 'Another verified 1483 read-back can queue the same 1482 again.' );
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertCount( 1, $this->reconciliation_pushes, 'The usual cooldown still applies to a correction.' );
		$this->allow_next_reconciliation_send( $id, $link_id );
		do_action( 'woodev_feed_test_flush_sync', $other );
		$this->assertCount( 1, $this->reconciliation_pushes );
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertSame( [ [ $id, $link_id, '1482.00' ], [ $id, $link_id, '1482.00' ] ], $this->reconciliation_pushes );
	}

	public function test_price_reconciliation_leaves_newer_edits_and_send_state_alone(): void {
		global $wpdb;

		[ $account, $link_id, $product ] = $this->settled_reconciliation_offer();
		$id      = $account->id();
		$gateway = $this->adapter->export_gateway();
		$prices  = $gateway->price_reconciliation();
		$table   = $this->schema->table_name( 'sync_state', $wpdb->prefix );
		$key     = [ 'account_id' => $id, 'link_id' => $link_id, 'kind' => 'price', 'warehouse_id' => 0 ];
		$sql     = $wpdb->prepare( 'SELECT * FROM %i WHERE account_id = %d AND link_id = %d AND kind = %s', $table, $id, $link_id, 'price' );
		$settled = $wpdb->get_row( $sql, ARRAY_A );

		$this->assertTrue( $gateway->observe_import_report( $id, 'A', 1, 'success' ) );
		$target = $prices->target( $id, $link_id, 'whole-price', 'A', 1 );
		$this->assertNotNull( $target );

		foreach ( [
			[ 'in_flight_payload' => $settled['pending_payload'], 'in_flight_rev' => $settled['pending_rev'], 'task_id' => 15 ],
			[ 'in_flight_payload' => $settled['pending_payload'], 'in_flight_rev' => $settled['pending_rev'] ],
			[ 'refused_payload' => $settled['pending_payload'], 'error_code' => 'refused' ],
			[ 'error_code' => 'price_group_differs' ],
			[ 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ), 'attempts' => 1 ],
		] as $changes ) {
			$wpdb->update( $table, $changes, $key );
			$before = $wpdb->get_row( $sql, ARRAY_A );
			$this->assertNull( $prices->target( $id, $link_id, 'whole-price', 'A', 1 ) );
			$this->assertFalse( $prices->queue( $target ) );
			$this->assertSame( $before, $wpdb->get_row( $sql, ARRAY_A ) );
			$wpdb->update( $table, array_intersect_key( $settled, $changes ), $key );
		}

		// A real newer calculation becomes pending after this report's target was captured.
		$product->set_regular_price( '1240.00' );
		$product->set_price( '1240.00' );
		$product->save();
		$pending = $wpdb->get_row( $sql, ARRAY_A );
		$this->assertGreaterThan( (int) $settled['pending_rev'], (int) $pending['pending_rev'] );
		$this->assertFalse( $prices->queue( $target ) );
		$this->assertSame( $pending, $wpdb->get_row( $sql, ARRAY_A ) );

		// Return to the old payload. The newer revision must win even when the shared calculation matches again.
		$product->set_regular_price( '1234.50' );
		$product->set_price( '1234.50' );
		$product->save();
		$this->assertFalse( $prices->queue( $target ) );
		$this->assertNotNull( $prices->target( $id, $link_id, 'whole-price', 'A', 1 ) );
		$this->assertSame( [], $this->reconciliation_pushes );
	}

	public function test_price_reconciliation_requires_current_report_feed_version_and_live_link(): void {
		global $wpdb;

		[ $account, $link_id ] = $this->settled_reconciliation_offer();
		$id      = $account->id();
		$gateway = $this->adapter->export_gateway();
		$prices  = $gateway->price_reconciliation();
		$this->assertTrue( $gateway->observe_import_report( $id, 'A', 1, 'success' ) );
		$target = $prices->target( $id, $link_id, 'whole-price', 'A', 1 );
		$this->assertNotNull( $target );
		$this->assertFalse( $gateway->observe_import_report( $id, 'B', 2, 'processing' ) );
		$this->assertFalse( $prices->queue( $target ) );
		$this->assertTrue( $gateway->observe_import_report( $id, 'B', 2, 'success' ) );
		$target = $prices->target( $id, $link_id, 'whole-price', 'B', 2 );
		$this->assertNotNull( $target );

		// Replace only the stored content, leaving the offer id and calculated price unchanged.
		$gateway->receive_export_claim( $account, static function (): void {} );
		$gateway->submit( $account, [ $link_id => [ 'article' => 'whole-price', 'item' => [ 'id' => 'whole-price', 'text' => 'new content' ], 'price' => '1482.00' ] ], 'export_batch' );
		$this->assertFalse( $prices->queue( $target ) );
		$this->assertNull( $prices->target( $id, $link_id, 'whole-price', 'B', 2 ) );
		$this->build( $account );
		$this->fetch( $account );
		$this->assertTrue( $gateway->observe_import_report( $id, 'C', 3, 'success' ) );
		$target = $prices->target( $id, $link_id, 'whole-price', 'C', 3 );
		$this->assertNotNull( $target );

		$this->links()->update_settings( $link_id, [ 'sync_price' => false ] );
		$this->assertFalse( $prices->queue( $target ) );
		$this->links()->update_settings( $link_id, [ 'sync_price' => true ] );
		$this->links()->set_state( $link_id, Link_Record::STATE_ARCHIVED );
		$this->assertFalse( $prices->queue( $target ) );
		$this->links()->set_state( $link_id, Link_Record::STATE_CREATED );
		// The link store starts its own transaction, which would commit this test's pending refresh.
		$this->assertSame( 1, $wpdb->delete( $this->schema->table_name( 'links', $wpdb->prefix ), [ 'link_id' => $link_id ] ) );
		$this->assertFalse( $prices->queue( $target ) );
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertSame( [], $this->reconciliation_pushes );
	}

	private function settled_reconciliation_offer(): array {
		$account = $this->account( 'reconciliation' );
		$id      = $account->id();
		$this->accounts->update_fields( $id, [ 'price_direction' => Wpdb_Account_Store::PRICE_TO_MARKETPLACE ] );
		$this->accounts->update_settings(
			$id,
			static fn( array $settings ): array => [ 'price_rule' => [ 'markup_kind' => 'percent', 'markup' => '20', 'rounding' => 'to_1' ] ] + $settings
		);
		$account = $this->accounts->get( $id );
		$product = new \WC_Product_Simple();
		$product->set_name( 'whole-price' );
		$product->set_regular_price( '1234.50' );
		$product->set_price( '1234.50' );
		$product->save();
		$link_id = $this->submit_position( $account, $product, 'whole-price', '741', '1482.00' );
		$this->links()->update_settings( $link_id, [ 'sync_price' => true ] );
		do_action( 'woocommerce_product_object_updated_props', $product, [ 'price' ] );
		$this->build( $account );
		$this->assertStringContainsString( 'price="1482.00"', $this->fetch( $account )[1] );
		do_action( 'woodev_feed_test_flush_sync', $id );
		$this->assertSame( [ [ $id, $link_id, '1482.00' ] ], $this->reconciliation_pushes, implode( "\n", $this->flow_errors ) );
		$this->reconciliation_pushes = [];

		return [ $account, $link_id, $product ];
	}

	private function allow_next_reconciliation_send( int $account_id, int $link_id ): void {
		global $wpdb;

		$this->assertSame(
			1,
			$wpdb->update(
				$this->schema->table_name( 'sync_state', $wpdb->prefix ),
				[ 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ],
				[ 'account_id' => $account_id, 'link_id' => $link_id, 'kind' => 'price' ]
			)
		);
	}

	public function test_catalog_value_saves_coalesce_into_an_account_scoped_refresh_with_inheritance_and_conditions(): void {
		global $wpdb;

		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$first = $this->account( 'one' );
		$other = $this->account( 'two' );
		$gateway = $this->adapter->export_gateway();
		$gateway->capture_catalog = true;
		$this->adapter->catalog_override = new class() implements Conditional_Catalog_Schema {
			public function categories(): array { return []; }
			public function fields( array $remote_category ): array { return []; }
			public function search_dictionary( Field_Definition $field, string $term ): array { return []; }
			public function field_rules( array $remote_category ): array {
				$enabled = [ 'operator' => 'and', 'pairs' => [ [ 'field' => 'Trigger', 'operator' => 'value', 'values' => [ 'enabled' ] ] ] ];
				return [ 'Address' => [ 'required' => $enabled ], 'HiddenNote' => [ 'hidden' => $enabled ] ];
			}
		};
		$this->adapter->export_facts()->facts['fields'] = [
			new Field_Definition( 'Address', 'Address', false, Field_Definition::TYPE_STRING ),
		];

		$warehouses = new Warehouse_Options( new Wpdb_Catalog_Cache( $wpdb, $table( 'catalog_cache' ) ) );
		$settings = new Accounts_Sections( $this->accounts, $this->adapter, new Account_Status( $this->accounts, $this->adapter ), $warehouses, 'feed-test' );
		$address_id = Accounts_Sections::setting_id( (string) $first->id(), 'catalog_value_address' );
		$settings->write( $address_id, 'account original' );
		$settings->write( Accounts_Sections::setting_id( (string) $first->id(), 'catalog_value_hidden_note' ), 'hidden fixture value' );

		$mappings = new Wpdb_Mapping_Store( $wpdb, $table( 'mappings' ), $table( 'mapping_terms' ) );
		$category = [ 'id' => 73 ];
		$sources = [ 'Trigger' => [ 'source' => Source::FIXED, 'value' => 'enabled' ] ];
		$mapping_id = $mappings->create( 'Mapped', null, $category, null, $sources );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Parent' );
		$parent->save();
		$links = $this->links();
		$links->insert_if_absent( Link_Record::parent_row( $first->id(), $parent->get_id(), [ 'mapping_id' => $mapping_id ] ) );
		$parent_link_id = (int) $links->find( $first->id(), $parent->get_id() )->link_id();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation_link_id = $this->manage( $first, $variation, 'variation-af8' );
		$other_link_id = $this->manage( $other, $variation, 'variation-af8' );
		$removed = new \WC_Product_Simple();
		$removed_link_id = $this->manage( $first, $removed, 'removed-af8' );
		wp_trash_post( $removed->get_id() );
		$this->build( $first );
		$this->refresh( $first );

		$removed_item = $this->stored_item( $first, $removed_link_id );
		$this->assertIsArray( $removed_item );
		$other_item = $this->stored_item( $other, $other_link_id );
		$catalog = function () use ( $first, $variation_link_id ): array {
			return json_decode( $this->stored_item( $first, $variation_link_id )['item'], true, 512, JSON_THROW_ON_ERROR )['catalog'];
		};
		$this->assertSame( [ 'address' => 'account original', 'hidden_source' => false, 'hidden_override' => false ], $catalog() );

		$builds = $gateway->builds;
		$settings->write( $address_id, 'account intermediate' );
		$settings->write( $address_id, 'account final' );
		$settings->write( $address_id, 'account final' );
		$this->refresh( $first );
		$this->assertSame( ++$builds, $gateway->builds, 'Repeated account saves refresh the active variation once.' );
		$this->assertSame( 'account final', $catalog()['address'] );
		$this->assertSame( [], $this->pending_refreshes( $other ) );
		$this->assertSame( $other_item, $this->stored_item( $other, $other_link_id ) );
		$this->assertSame( $removed_item, $this->stored_item( $first, $removed_link_id ) );
		$settings->write( $address_id, 'account final' );
		$this->assertSame( [], $this->pending_refreshes( $first ), 'A no-op save does not queue a fresh job.' );

		$mappings->update( $mapping_id, 'Mapped', $category, null, $sources + [ 'Address' => [ 'source' => Source::FIXED, 'value' => 'mapped' ] ] );
		$this->refresh( $first );
		$this->assertSame( 'mapped', $catalog()['address'] );
		$this->refresh( $other ); // Mapping edits visit all accounts and filter out links that use a different mapping.
		$this->assertSame( $other_item, $this->stored_item( $other, $other_link_id ) );
		$links->update_attribute_overrides( $parent_link_id, [ 'Address' => Catalog_Value_Fields::entries( 'parent override' ) ] );
		$this->refresh( $first );
		$this->assertSame( 'parent override', $catalog()['address'] );
		$builds = $gateway->builds;
		$links->update_attribute_overrides( $variation_link_id, [ 'Address' => Catalog_Value_Fields::entries( 'variation override' ) ] );
		$settings->write( $address_id, 'account changed beside the variation' );
		$this->refresh( $first );
		$this->assertSame( $builds + 1, $gateway->builds, 'Account and variation writes coalesce into one rebuild.' );
		$this->assertSame( 'variation override', $catalog()['address'] );

		$links->update_attribute_overrides( $variation_link_id, [ 'Address' => Catalog_Value_Fields::entries( 'variation override' ) ] );
		$this->assertSame( [], $this->pending_refreshes( $first ) );
		$last_good = $this->stored_item( $first, $variation_link_id );
		$builds = $gateway->builds;
		$links->update_attribute_overrides( $variation_link_id, [ 'Address' => Catalog_Value_Fields::entries( '' ) ] );
		$this->refresh( $first );
		$this->assertSame( $builds, $gateway->builds, 'AF7 validation rejects the explicit blank before building an item.' );
		$this->assertSame( $last_good, $this->stored_item( $first, $variation_link_id ) );
		$this->assertSame( 'feed_rebuild_failed', $links->last_error( $variation_link_id )['code'] );
		$links->update_attribute_overrides( $variation_link_id, [ 'Address' => null ] );
		$this->refresh( $first );
		$this->assertSame( 'parent override', $catalog()['address'] );
		$this->assertSame( $removed_item, $this->stored_item( $first, $removed_link_id ) );
		$this->assertSame( [], $this->pending_refreshes( $other ) );
		$this->assertSame( $other_item, $this->stored_item( $other, $other_link_id ) );
	}

	public function test_account_only_listing_text_controls_refresh_and_keep_the_last_valid_snapshot(): void {
		global $wpdb;

		$account = $this->account( 'af12' );
		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$warehouses = new Warehouse_Options( new Wpdb_Catalog_Cache( $wpdb, $table( 'catalog_cache' ) ) );
		$settings = new Accounts_Sections( $this->accounts, $this->adapter, new Account_Status( $this->accounts, $this->adapter ), $warehouses, 'feed-test' );
		$field = Accounts_Sections::setting_id( (string) $account->id(), 'catalog_value_listing_text' );
		$settings->write( $field, 'Initial description' );

		$mappings = new Wpdb_Mapping_Store( $wpdb, $table( 'mappings' ), $table( 'mapping_terms' ) );
		$mapping_id = $mappings->create( 'AF12 fixture', null, [ 'id' => 73 ], null, [] );
		$term = wp_insert_term( 'AF12 fixture', 'product_cat' );
		$this->assertIsArray( $term );
		$mappings->link_term_if_absent( $term['term_id'], $mapping_id );
		$product = new \WC_Product_Simple();
		$product->set_category_ids( [ $term['term_id'] ] );
		$link_id = $this->manage( $account, $product, 'af12-product' );
		$this->assertStringContainsString( 'Initial description', $this->stored_item( $account, $link_id )['item'] );

		$settings->write( $field, str_repeat( 'ё', 7500 ) );
		$this->refresh( $account );
		$last_good = $this->stored_item( $account, $link_id );
		$item = json_decode( $last_good['item'], true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( str_repeat( 'ё', 7500 ), $item['text'] );
		$builds = $this->adapter->export_gateway()->builds;

		$settings->write( $field, str_repeat( 'ё', 7501 ) );
		$this->refresh( $account );
		$this->assertSame( $builds, $this->adapter->export_gateway()->builds );
		$this->assertSame( $last_good, $this->stored_item( $account, $link_id ) );
		$error = $this->links()->last_error( $link_id );
		$this->assertSame( 'feed_rebuild_failed', $error['code'] );
		$this->assertStringContainsString( 'Описание длиннее 7500 знаков', $error['text'] );

		$settings->write( $field, 'Recovered description' );
		$this->refresh( $account );
		$this->assertStringContainsString( 'Recovered description', $this->stored_item( $account, $link_id )['item'] );
	}

	private function stored_item( Account $account, int $link_id ): ?array {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT id, article, item, price FROM %i WHERE account_id = %d AND link_id = %d', $this->schema->table_name( 'feed_items', $wpdb->prefix ), $account->id(), $link_id ), ARRAY_A );
	}

	public function test_feed_tab_and_products_preview_reject_the_same_unresolved_currency_as_refresh(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$product = new \WC_Product_Simple();
		$link_id = $this->manage( $account, $product, 'unresolved-currency' );
		update_option( 'woocommerce_currency', 'USD' );
		$product->set_regular_price( '42.75' );
		$product->set_price( '42.75' );
		$product->save();
		$this->refresh( $account );
		$reason = $this->links()->last_error( $link_id )['text'];
		$this->assertStringContainsString( 'Курс валюты', $reason );

		$plugin = $this->createMock( Marketplace_Plugin::class );
		$plugin->method( 'get_id' )->willReturn( 'feed-test' );
		$plugin->method( 'get_version' )->willReturn( '1.0' );
		$plugin->method( 'get_marketplace_adapter' )->willReturn( $this->adapter );
		$tab_builder = new \ReflectionMethod( Embedded_Screens::class, 'product_tab' );
		$context_builder = new \ReflectionMethod( Site_Products_Module::class, 'export_contexts' );
		$variation_actions = ( new \ReflectionClass( Variation_Bulk_Actions::class ) )->newInstanceWithoutConstructor();
		if ( PHP_VERSION_ID < 80100 ) {
			$tab_builder->setAccessible( true );
			$context_builder->setAccessible( true );
		}
		$tab = $tab_builder->invoke( null, $plugin, $this->adapter, $this->accounts, $wpdb, new Admin_Guard(), new Screen_Names( 'feed-test', 'Feed' ), '', $variation_actions );
		$reader = new \ReflectionProperty( $tab, 'reader' );
		if ( PHP_VERSION_ID < 80100 ) {
			$reader->setAccessible( true );
		}
		$block = $reader->getValue( $tab )->offer_block( $account, $product );
		$this->assertSame( [ $reason ], array_column( $block['validation']['errors'], 'message' ) );

		$table = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$ledger = new Wpdb_Task_Ledger( $wpdb, $table( 'tasks' ), $table( 'task_items' ) );
		foreach ( [ $this->adapter, new Fake_Marketplace_Adapter() ] as $adapter ) {
			$contexts = $context_builder->invoke( null, $adapter, $wpdb, $this->links(), $ledger, $table );
			$service  = new Export_Service( $this->links(), $contexts, new Export_Scheduler( new Job_Names( 'feed-test' ) ), $adapter->export_facts(), new Export_Validator( [] ) );
			$preview  = $service->preview( $account, [ $product->get_id() ] );
			$this->assertSame( $adapter instanceof Feed_Document ? [ $product->get_id() ] : [], $preview->blocked_ids() );
		}
	}

	public function test_rejected_prices_preserve_the_snapshot_and_are_filterable(): void {
		global $wpdb;

		$account = $this->account( 'one' );
		$product = new \WC_Product_Simple();
		$link_id = $this->manage( $account, $product, 'price-error' );
		$before  = $this->stored_item( $account, $link_id );
		$links   = $this->links();
		$this->adapter->validate_selling_price = true;
		$links->set_price_override( $link_id, [ 'old_price' => [ 'kind' => 'fixed', 'value' => '18.00' ] ] );
		$product->set_regular_price( '22.00' );
		$product->set_price( '22.00' );
		$product->save();
		$this->refresh( $account );
		$this->assertSame( $before, $this->stored_item( $account, $link_id ) );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertStringContainsString( 'Старая цена', $links->last_error( $link_id )['text'] );

		$table  = fn( string $name ): string => $this->schema->table_name( $name, $wpdb->prefix );
		$reader = new Site_Products_Reader( $wpdb, $table( 'links' ), $table( 'sync_state' ), null, new Feed_Item_Store( $wpdb, $table( 'feed_items' ) ) );
		$filter = new Site_Products_Filter( $account->id(), '', 0, true );
		$this->assertSame( [ $product->get_id() ], $reader->page( $filter, 1, 25 )['ids'] );

		$this->adapter->validate_selling_price = false;
		$links->set_price_override( $link_id, null );
		$product->set_regular_price( '' );
		$product->set_price( '' );
		$product->save();
		$this->adapter->export_gateway()->fallback_price = '0.00';
		$this->refresh( $account );
		$this->assertSame( $before, $this->stored_item( $account, $link_id ) );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertSame( 'feed_rebuild_failed', $links->last_error( $link_id )['code'] );

		$this->adapter->export_gateway()->fallback_price = '25.50';
		update_post_meta( $product->get_id(), '_af2b_test_value', 'new fallback' );
		$this->refresh( $account );
		$this->assertSame( array_replace( $before, [ 'price' => '25.50' ] ), $this->stored_item( $account, $link_id ) );
		$this->assertSame( [], $reader->page( $filter, 1, 25 )['ids'] );
	}

	private function links(): Wpdb_Link_Store {
		global $wpdb;

		$feed = new Feed_Item_Store( $wpdb, $this->schema->table_name( 'feed_items', $wpdb->prefix ) );
		return new Wpdb_Link_Store( $wpdb, $this->schema->table_name( 'links', $wpdb->prefix ), $this->schema->table_name( 'link_ids', $wpdb->prefix ), null, $feed );
	}

	private function manage( Account $account, \WC_Product $product, string $sku, string $price = '17.25' ): int {
		$product->set_name( $sku );
		$product->set_sku( $sku );
		$product->set_regular_price( $price );
		$product->set_price( $price );
		$product->save();
		$links = $this->links();
		$this->assertTrue( $links->insert_if_absent( Link_Record::offer( $account->id(), $product->get_id(), $product->get_parent_id(), $sku, [ 'card_state' => Link_Record::STATE_QUEUED ] ) ) );
		$id = $links->find( $account->id(), $product->get_id() )->link_id();
		do_action( 'woodev_feed_test_export_batch', $account->id(), [ $id ], 0 );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $links->get( $id )->card_state() );
		$this->build( $account );

		return $id;
	}

	private function pending_refreshes( Account $account ): array {
		return as_get_scheduled_actions(
			[
				'hook'   => 'woodev_feed_test_feed_refresh',
				'args'   => [ $account->id() ],
				'group'  => 'woodev-feed-test',
				'status' => 'pending',
			],
			'ids'
		);
	}

	private function refresh( Account $account ): void {
		$pending = $this->pending_refreshes( $account );
		$this->assertCount( 1, $pending );
		$id = reset( $pending );
		\ActionScheduler_QueueRunner::instance()->process_action( $id, 'AF2b test' );
		$logs = array_map( static fn( $entry ) => $entry->get_message(), \ActionScheduler::logger()->get_logs( $id ) );
		$this->assertSame( 'complete', \ActionScheduler::store()->get_status( $id ), implode( "\n", $logs ) );
	}

	public function test_account_deletion_and_explicit_uninstall_remove_only_their_own_files(): void {
		global $wpdb;

		$account = $this->account( 'to-delete' );
		$other   = $this->account( 'to-keep' );
		foreach ( [ $account, $other ] as $seller ) {
			$this->submit( $seller, 1, 1 );
			$this->build( $seller );
		}
		$this->submit( $account, 2, 40 );
		$this->build( $account );
		$this->withdraw_fixture_items( $account, 20 );
		$this->build( $account );
		$gateway   = $this->adapter->export_gateway();
		$hold      = $gateway->feed_status( $account->id() )['hold'];
		$this->assertSame( 21, $hold['removed'] );
		$url       = $this->url( $account );
		$directory = dirname( $this->files( $account )->path( 'published' ) );
		$this->assertSame( 200, $this->request( $url )[0]->get_status() );

		$plugin = $this->createMock( Marketplace_Plugin::class );
		$plugin->method( 'get_id' )->willReturn( 'feed-test' );
		$plugin->method( 'get_marketplace_adapter' )->willReturn( $this->adapter );
		$this->accounts->set_enabled( $account->id(), false );
		Deletion_Module::build( $plugin, $this->accounts, $wpdb )['job']->run( $account->id() );

		$this->assertNull( $this->accounts->get( $account->id() ) );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		$this->assertNull( $this->storage()->token( $account->id() ) );
		$this->assertDirectoryDoesNotExist( $directory );
		$this->assertSame( 404, $this->request( $url )[0]->get_status() );
		$table = $this->schema->table_name( 'feed_items', $wpdb->prefix );
		$this->assertSame( [ $other->id() ], array_map( 'intval', $wpdb->get_col( "SELECT account_id FROM {$table}" ) ) );
		$this->assertSame( 200, $this->fetch( $other )[0]->get_status() );

		$root = dirname( $this->files( $other )->path( 'published' ), 2 );
		Uninstaller::remember_tables( $this->schema, 'feed-test' );
		$base_schema = new Schema( $this->adapter->id() );
		Uninstaller::run( $wpdb, $base_schema, 'feed-test' );
		$this->assertDirectoryExists( $root );
		update_option( 'woodev_feed-test_' . Uninstaller::DELETE_DATA_SETTING, 'yes' );
		Uninstaller::run( $wpdb, $base_schema, 'feed-test' );
		$this->assertDirectoryDoesNotExist( $root );
		$this->assertNull( $this->storage()->token( $other->id() ) );
	}

	public function test_assets_remain_available_before_and_after_releasing_a_held_generation(): void {
		add_filter( 'woodev_marketplace_feed_hold_min_removed', static fn(): int => 1 );
		$account = $this->account( 'held-assets' );
		$product = new \WC_Product_Simple();
		$product->set_gallery_image_ids( [ $this->attachment( 'held' ) ] );
		$id = $this->manage( $account, $product, 'held' );
		$this->refresh( $account );
		$photo = json_decode( $this->stored_item( $account, $id )['item'], true )['urls'][0];
		$gateway = $this->adapter->export_gateway();

		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'private' ] );
		$this->build( $account );
		$hold = $gateway->feed_status( $account->id() )['hold'];
		$this->assertSame( 1, $hold['removed'] );
		$this->assertSame( 'fixture held', $this->request( $photo )[1] );
		$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $hold['candidate_id'] ) );
		$this->assertStringContainsString( '<DateEnd>', $this->fetch( $account )[1] );
		$this->assertSame( 'fixture held', $this->request( $photo )[1] );
	}

	public function test_assets_dirty_reference_blocks_confirmation_until_refresh_replaces_the_candidate(): void {
		global $wpdb;
		add_filter( 'woodev_marketplace_feed_hold_min_removed', static fn(): int => 1 );
		add_filter( 'woodev_marketplace_feed_hold_removed_fraction', '__return_zero' );
		$account = $this->account( 'held-dirty-assets' );
		$source = $this->attachment( 'held-dirty' );
		$active = new \WC_Product_Simple();
		$active->set_gallery_image_ids( [ $source ] );
		$id = $this->manage( $account, $active, 'held-dirty' );
		$this->refresh( $account );
		$closed = new \WC_Product_Simple();
		$this->manage( $account, $closed, 'withdrawn' );
		$this->refresh( $account );
		wp_update_post( [ 'ID' => $closed->get_id(), 'post_status' => 'private' ] );
		$this->build( $account );

		$gateway = $this->adapter->export_gateway();
		$files = $this->files( $account );
		$state = $files->read( 'build.json' );
		$published = $files->publication();
		$refs = new Feed_References( $wpdb, $this->schema->table_name( 'feed_refs', $wpdb->prefix ), $this->schema->table_name( 'feed_items', $wpdb->prefix ) );
		file_put_contents( get_attached_file( $source ), 'updated while held' );
		// Record a durable media event without scheduling a refresh or writing refresh.json.
		$this->assertSame( [ $account->id() ], $refs->signal( $source ) );
		$this->assertSame( [], $files->read( 'refresh.json' ) );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $state['hold']['candidate_id'] ) );
		$this->assertSame( $state, $files->read( 'build.json' ) );
		$this->assertSame( $published, $files->publication() );

		do_action( 'woodev_feed_test_feed_refresh', $account->id() );
		$this->build( $account );
		$replacement = $gateway->feed_status( $account->id() )['hold'];
		$this->assertNotSame( $state['hold']['candidate_id'], $replacement['candidate_id'] );
		$this->assertFalse( $gateway->confirm_held_feed( $account->id(), $state['hold']['candidate_id'] ) );
		$this->assertTrue( $gateway->confirm_held_feed( $account->id(), $replacement['candidate_id'] ) );
		$photo = json_decode( $this->stored_item( $account, $id )['item'], true )['urls'][0];
		$this->assertStringContainsString( $photo, $this->fetch( $account )[1] );
		$this->assertSame( 'updated while held', $this->request( $photo )[1] );
	}

	public function test_assets_refresh_own_and_parent_variation_dependencies_and_retain_the_last_good_snapshot(): void {
		$account = $this->account( 'asset-refresh' );
		$shared = $this->attachment( 'shared' );
		$parent_only = $this->attachment( 'parent-only' );
		$unrelated = $this->attachment( 'unrelated' );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Fixture parent' );
		$parent->set_status( 'publish' );
		$parent->set_gallery_image_ids( [ $shared, $parent_only ] );
		$parent->save();

		$own = $this->photo_variation( $parent, [ $shared ] );
		$fallback = $this->photo_variation( $parent, [] );
		$removed = $this->photo_variation( $parent, [ $shared ] );
		$other = $this->photo_variation( $parent, [ $unrelated ] );
		$ids = [];
		foreach ( [ $own, $fallback, $removed, $other ] as $index => $product ) {
			$ids[] = $this->manage( $account, $product, 'photo-' . $index );
		}
		$this->refresh( $account );
		wp_update_post( [ 'ID' => $removed->get_id(), 'post_status' => 'private' ] );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );

		$gateway = $this->adapter->export_gateway();
		$gateway->products_built = [];
		$old = json_decode( $this->stored_item( $account, $ids[0] )['item'], true );
		$old_fallback = json_decode( $this->stored_item( $account, $ids[1] )['item'], true );
		$this->assertSame( [ $shared ], $old['attachments'] );
		$this->assertSame( [ $shared, $parent_only ], $old_fallback['attachments'] );
		$this->assertSame( $old['urls'][0], $old_fallback['urls'][0] );

		$path = get_attached_file( $shared );
		$mtime = filemtime( $path );
		file_put_contents( $path, 'replacement bytes' );
		touch( $path, $mtime );
		do_action( 'woodev_marketplace_feed_attachment_changed', $shared );
		update_post_meta( $shared, '_wp_attachment_metadata', [ 'width' => 999 ] );
		do_action( 'woodev_marketplace_feed_attachment_changed', $shared );
		$this->assertCount( 1, $this->pending_refreshes( $account ) );
		$gateway->refuse_product = $own->get_id();
		$this->refresh( $account );
		$this->assertSame( [ $own->get_id(), $fallback->get_id() ], $gateway->products_built );
		$this->assertSame( $old, json_decode( $this->stored_item( $account, $ids[0] )['item'], true ) );
		$updated = json_decode( $this->stored_item( $account, $ids[1] )['item'], true );
		$this->assertNotSame( $old['urls'][0], $updated['urls'][0] );
		$this->assertSame( 'fixture shared', $this->request( $old['urls'][0] )[1] );
		$this->assertSame( 'replacement bytes', $this->request( $updated['urls'][0] )[1] );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );

		$gateway->products_built = [];
		$gateway->refuse_product = 0;
		$this->assertInstanceOf( \WP_Post::class, wp_delete_attachment( $shared, true ) );
		$this->refresh( $account );
		$this->assertSame( [ $own->get_id(), $fallback->get_id() ], $gateway->products_built );
		$this->assertSame( [], json_decode( $this->stored_item( $account, $ids[0] )['item'], true )['urls'] );
		$this->assertSame( [ $updated['urls'][1] ], json_decode( $this->stored_item( $account, $ids[1] )['item'], true )['urls'] );
		$this->assertStringContainsString( $old['urls'][0], $this->fetch( $account )[1] );
		$this->assertSame( 'fixture shared', $this->request( $old['urls'][0] )[1] );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );
		$this->assertSame( 1, substr_count( $this->fetch( $account )[1], $old['urls'][0] ), 'Only the withdrawn snapshot still prints the old photo.' );
		$this->assertSame( 'fixture shared', $this->request( $old['urls'][0] )[1], 'A just-retired generation still holds its assets.' );
		$this->assertFileExists( get_attached_file( $parent_only ) );
	}

	public function test_assets_revisit_a_source_changed_during_the_first_export_and_skip_a_byte_identical_publication(): void {
		$account = $this->account( 'asset-race' );
		$source = $this->attachment( 'race' );
		$product = new \WC_Product_Simple();
		$product->set_gallery_image_ids( [ $source ] );
		$this->adapter->export_gateway()->change_after_stage = $source;
		$id = $this->manage( $account, $product, 'first-export-race' );
		$first = json_decode( $this->stored_item( $account, $id )['item'], true );
		$this->assertSame( 'fixture race', $this->request( $first['urls'][0] )[1] );
		// Model an auto-admission event already waiting when the raced first snapshot commits.
		$this->files( $account )->write( 'refresh.json', [ 'pending' => [ 'publish' => [ $product->get_id() => true ] ] ] );
		$this->refresh( $account );
		$second = json_decode( $this->stored_item( $account, $id )['item'], true );
		$this->assertSame( 'raced bytes', $this->request( $second['urls'][0] )[1] );
		$this->assertNotSame( $first['urls'][0], $second['urls'][0] );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );
		$generation = $this->files( $account )->publication();

		update_post_meta( $source, '_wp_attachment_metadata', [ 'width' => 999 ] );
		$this->refresh( $account );
		$this->assertSame( [], $this->pending( $account ) );
		$this->assertSame( $generation, $this->files( $account )->publication() );
		$this->assertSame( $second, json_decode( $this->stored_item( $account, $id )['item'], true ) );
	}

	public function test_assets_revisit_a_source_changed_during_restore_without_waiting_for_the_daily_job(): void {
		$account = $this->account( 'asset-restore-race' );
		$source = $this->attachment( 'restore-race' );
		$product = new \WC_Product_Simple();
		$product->set_gallery_image_ids( [ $source ] );
		$id = $this->manage( $account, $product, 'restore-race' );
		$this->refresh( $account );
		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'private' ] );
		$this->assertSame( 'complete', $this->build( $account ) );
		wp_update_post( [ 'ID' => $product->get_id(), 'post_status' => 'publish' ] );
		as_unschedule_all_actions( 'woodev_feed_test_feed_refresh', [ $account->id() ], 'woodev-feed-test' );
		$this->files( $account )->write( 'refresh.json', [] );

		$this->adapter->export_gateway()->change_after_stage = $source;
		$this->assertSame( 'complete', $this->build_without_product_reads( $account, true ) );
		$this->assertCount( 1, $this->pending_refreshes( $account ) );
		$restored = json_decode( $this->stored_item( $account, $id )['item'], true );
		$this->assertSame( 'fixture restore-race', $this->request( $restored['urls'][0] )[1] );
		$this->refresh( $account );
		$updated = json_decode( $this->stored_item( $account, $id )['item'], true );
		$this->assertSame( 'raced bytes', $this->request( $updated['urls'][0] )[1] );
	}

	public function test_assets_retry_interrupted_staging_with_backoff_and_settle_a_persistent_failure(): void {
		$account = $this->account( 'asset-storage-retry' );
		$source = $this->attachment( 'storage-retry' );
		$product = new \WC_Product_Simple();
		$product->set_gallery_image_ids( [ $source ] );
		$id = $this->manage( $account, $product, 'storage-retry' );
		$this->refresh( $account );
		$last_good = $this->stored_item( $account, $id )['item'];
		$files = $this->files( $account );
		$obstacle = $files->path( 'asset-stage.json.tmp' );
		mkdir( $obstacle );
		file_put_contents( get_attached_file( $source ), 'recovered media' );
		do_action( 'woodev_marketplace_feed_attachment_changed', $source );
		$this->refresh( $account );
		$this->assertSame( $last_good, $this->stored_item( $account, $id )['item'] );

		$checkpoint = $files->read( 'refresh.json' );
		$this->assertSame( 1, $checkpoint['retry_attempt'] );
		$this->assertGreaterThan( time(), $checkpoint['retry_due'] );
		rmdir( $obstacle );
		$checkpoint['retry_due'] = time();
		$files->write( 'refresh.json', $checkpoint );
		$this->refresh( $account );
		$recovered = $this->stored_item( $account, $id )['item'];
		$this->assertNotSame( $last_good, $recovered );
		$this->assertSame( 'recovered media', $this->request( json_decode( $recovered, true )['urls'][0] )[1] );

		mkdir( $obstacle );
		do_action( 'woodev_marketplace_feed_attachment_changed', $source );
		for ( $attempt = 1; $attempt <= 4; ++$attempt ) {
			$this->refresh( $account );
			$this->assertSame( $recovered, $this->stored_item( $account, $id )['item'] );
			$checkpoint = $files->read( 'refresh.json' );
			if ( $attempt < 4 ) {
				$this->assertSame( $attempt, $checkpoint['retry_attempt'] );
				$checkpoint['retry_due'] = time();
				$files->write( 'refresh.json', $checkpoint );
			}
		}
		rmdir( $obstacle );
		$this->assertSame( [], $files->read( 'refresh.json' ) );
		$this->assertSame( [], $this->pending_refreshes( $account ) );
	}

	public function test_assets_adopt_only_the_moved_storage_and_remember_it_for_standalone_uninstall(): void {
		global $wpdb;

		$account = $this->account( 'asset-relocation' );
		$source = $this->attachment( 'relocation' );
		$product = new \WC_Product_Simple();
		$product->set_gallery_image_ids( [ $source ] );
		$id = $this->manage( $account, $product, 'relocation' );
		$asset = json_decode( $this->stored_item( $account, $id )['item'], true )['urls'][0];
		$url = $this->url( $account );
		$old = dirname( $this->files( $account )->path( 'build.json' ), 2 );
		$holding = $this->directory . '/archived-storage';
		$foreign_base = $this->directory . '/foreign';
		$foreign_root = $foreign_base . '/' . basename( $old );
		$new_base = $this->directory . '/new-uploads';
		$moved = $new_base . '/' . basename( $old );
		mkdir( $foreign_root, 0777, true );
		touch( $foreign_root . '/storage.lock' );
		mkdir( $new_base );
		$this->assertTrue( rename( $old, $holding ) );
		$filter = static fn(): string => $foreign_base;
		add_filter( 'woodev_marketplace_feed_directory', $filter );
		$this->assertSame( 404, $this->request( $asset )[0]->get_status() );
		$this->assertSame( $old, dirname( $this->files( $account )->path( 'build.json' ), 2 ) );
		Uninstaller::remember_tables( $this->schema, 'feed-test' );
		update_option( 'woodev_feed-test_' . Uninstaller::DELETE_DATA_SETTING, 'yes' );
		try {
			Uninstaller::run( $wpdb, new Schema( $this->adapter->id() ), 'feed-test' );
			$this->fail( 'Uninstall must retain the recorded directory when relocation is unproven.' );
		} catch ( \RuntimeException $error ) {
			$this->assertStringContainsString( 'recorded catalogue asset directory', $error->getMessage() );
		}
		$this->assertDirectoryExists( $foreign_root );
		remove_filter( 'woodev_marketplace_feed_directory', $filter );

		$this->assertTrue( rename( $holding, $moved ) );
		$filter = static fn(): string => $new_base;
		add_filter( 'woodev_marketplace_feed_directory', $filter );
		$this->assertSame( 'fixture relocation', $this->request( $asset )[1] );
		$this->assertSame( 200, $this->request( $url )[0]->get_status() );
		$this->assertSame( $moved, dirname( $this->files( $account )->path( 'build.json' ), 2 ) );
		remove_filter( 'woodev_marketplace_feed_directory', $filter );
		Uninstaller::run( $wpdb, new Schema( $this->adapter->id() ), 'feed-test' );
		$this->assertDirectoryDoesNotExist( $moved );
		$this->assertDirectoryExists( $foreign_root );
		$this->assertFileExists( get_attached_file( $source ) );
	}

	public function test_assets_publish_one_generation_and_collect_only_when_no_snapshot_or_generation_holds_the_file(): void {
		global $wpdb;

		$account = $this->account( 'asset-generations' );
		$attachment = $this->attachment( 'generation' );
		$first = new \WC_Product_Simple();
		$first->set_gallery_image_ids( [ $attachment ] );
		$first_id = $this->manage( $account, $first, 'generation-first' );
		$second = new \WC_Product_Simple();
		$second->set_gallery_image_ids( [ $attachment ] );
		$second_id = $this->manage( $account, $second, 'generation-second' );
		$this->refresh( $account );

		$files = $this->files( $account );
		$generation = $files->publication()['generation'];
		$old = json_decode( $this->stored_item( $account, $first_id )['item'], true );
		$this->assertSame( $old['urls'], json_decode( $this->stored_item( $account, $second_id )['item'], true )['urls'] );
		$previous_xml = $this->fetch( $account )[1];
		$request = new \WP_REST_Request( 'GET', substr( $this->url( $account ), strlen( rest_url() ) - 1 ) );
		$response = $this->server->dispatch( $request );
		$barrier = fopen( $files->path( 'readers.lock' ), 'c' );
		try {
			$this->assertFalse( flock( $barrier, LOCK_EX | LOCK_NB ), 'A dispatched reader pins the generation until streaming finishes.' );
			ob_start();
			try {
				apply_filters( 'rest_pre_serve_request', false, $response, $request, $this->server );
				$this->assertSame( $previous_xml, ob_get_contents() );
			} finally {
				ob_end_clean();
			}
			$this->assertTrue( flock( $barrier, LOCK_EX | LOCK_NB ) );
		} finally {
			fclose( $barrier );
		}

		file_put_contents( get_attached_file( $attachment ), 'new generation' );
		do_action( 'woodev_marketplace_feed_attachment_changed', $attachment );
		$this->refresh( $account );
		$this->adapter->pause_next_fragment = true;
		$this->assertSame( 'complete', $this->build( $account ) );
		$checkpoint = $files->read( 'build.json' );
		$this->assertSame( 1, $checkpoint['count'] );
		$draft = $checkpoint['generation'];
		$this->assertNotSame( $generation, $draft );
		$this->assertSame( $previous_xml, $this->fetch( $account )[1] );
		file_put_contents( $files->path( 'building' ), '<interrupted', FILE_APPEND );
		$this->adapter->temporary_tail_failure = true;
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertSame( $previous_xml, $this->fetch( $account )[1] );
		$this->assertSame( 'fixture generation', $this->request( $old['urls'][0] )[1] );

		$this->adapter->temporary_tail_failure = false;
		$this->advance_backoff( $account );
		mkdir( $files->path( 'published.json.tmp' ) ); // Fail the pointer write after completing the draft and manifest.
		$this->assertSame( 'failed', $this->build( $account ) );
		$this->assertSame( $generation, $files->publication()['generation'] );
		$this->assertSame( $previous_xml, $this->fetch( $account )[1] );
		$this->assertSame( 'fixture generation', $this->request( $old['urls'][0] )[1] );

		rmdir( $files->path( 'published.json.tmp' ) );
		$this->advance_backoff( $account );
		$this->assertSame( 'complete', $this->build_without_product_reads( $account ) );
		$this->assertSame( $draft, $files->publication()['generation'] );
		$this->assertStringNotContainsString( '<interrupted', $this->fetch( $account )[1] );
		$this->assertStringNotContainsString( $old['urls'][0], $this->fetch( $account )[1] );
		$this->assertSame( 'fixture generation', $this->request( $old['urls'][0] )[1] );

		$table = $this->schema->table_name( 'feed_refs', $wpdb->prefix );
		$wpdb->update( $table, [ 'stamp' => 0 ], [ 'account_id' => $account->id(), 'kind' => 'file', 'ref' => $old['assets'][0] ] );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( 200, $this->request( $old['urls'][0] )[0]->get_status(), 'An expired stage reservation cannot release a retired generation.' );

		// An expired XML's photos can be collected even while a large membership is still being pruned.
		$refs = new Feed_References( $wpdb, $table, $this->schema->table_name( 'feed_items', $wpdb->prefix ) );
		foreach ( array_chunk( range( 10001, 11001 ), 200 ) as $ids ) {
			$refs->include_offers( $account->id(), $generation, array_fill_keys( $ids, '1' ) );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET stamp = 0 WHERE account_id = %d AND kind = 'generation' AND ref <> %s", $table, $account->id(), $files->publication()['generation'] ) );
		do_action( 'woodev_feed_test_feed_daily' );
		$this->assertSame( 'complete', $this->build( $account ) );
		$this->assertSame( 404, $this->request( $old['urls'][0] )[0]->get_status() );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE account_id = %d AND kind = 'offer' AND owner = %s", $table, $account->id(), $generation ) ) );
		$this->assertFileExists( get_attached_file( $attachment ) );
	}

	public function test_assets_explicit_erase_retries_after_revocation_and_uninstall_preserves_other_files(): void {
		global $wpdb;
		$account = $this->account( 'asset-erase' );
		$other = $this->account( 'asset-keep' );
		$attachment = $this->attachment( 'erase' );
		$asset_urls = [];
		foreach ( [ $account, $other ] as $seller ) {
			$product = new \WC_Product_Simple();
			$product->set_gallery_image_ids( [ $attachment ] );
			$id = $this->manage( $seller, $product, 'erase-' . $seller->id() );
			$asset_urls[] = json_decode( $this->stored_item( $seller, $id )['item'], true )['urls'][0];
		}

		$this->assertNotSame( $asset_urls[0], $asset_urls[1] );
		$url = $this->url( $account );
		$this->accounts->set_enabled( $account->id(), false );
		$this->assertSame( 200, $this->request( $url )[0]->get_status() );
		$this->assertSame( 'fixture erase', $this->request( $asset_urls[0] )[1] );
		$path = $this->files( $account )->path( 'readers.lock' );
		unlink( $path );
		mkdir( $path );
		$plugin = $this->createMock( Marketplace_Plugin::class );
		$plugin->method( 'get_id' )->willReturn( 'feed-test' );
		$plugin->method( 'get_marketplace_adapter' )->willReturn( $this->adapter );
		$job = Deletion_Module::build( $plugin, $this->accounts, $wpdb )['job'];
		$probe = as_schedule_single_action( time(), 'woodev_feed_test_erase_probe', [ $account->id() ], 'woodev-feed-test' );
		$seen = [];
		$observe = function ( int $action_id ) use ( $probe, $url, $asset_urls, &$seen ): void {
			if ( $probe === $action_id ) {
				$seen = [ $this->request( $url )[0]->get_status(), $this->request( $asset_urls[0] )[1] ];
			}
		};
		add_action( 'action_scheduler_canceled_action', $observe );
		try {
			$job->run( $account->id() );
		} finally {
			remove_action( 'action_scheduler_canceled_action', $observe );
		}
		$this->assertSame( [ 404, 'fixture erase' ], $seen, 'Revocation precedes even queue cleanup, while media is readable.' );
		$this->assertNotNull( $this->accounts->get( $account->id() ), 'A failed reader barrier leaves account erasure retryable.' );
		$this->assertFileExists( dirname( $path ) . '/asset-' . basename( $asset_urls[0] ) );

		rmdir( $path );
		$job->run( $account->id() );
		$this->assertNull( $this->accounts->get( $account->id() ) );
		$this->assertDirectoryDoesNotExist( dirname( $path ) );
		$this->assertSame( 404, $this->request( $asset_urls[0] )[0]->get_status() );
		$this->assertSame( 'fixture erase', $this->request( $asset_urls[1] )[1] );

		$original = get_attached_file( $attachment );
		$foreign  = $this->directory . '/another-plugin.png';
		file_put_contents( $foreign, 'unrelated file' );
		Uninstaller::remember_tables( $this->schema, 'feed-test' );
		$base_schema = new Schema( $this->adapter->id() );
		Uninstaller::run( $wpdb, $base_schema, 'feed-test' );
		$this->assertSame( 200, $this->request( $asset_urls[1] )[0]->get_status() );
		$other_path = dirname( $this->files( $other )->path( 'readers.lock' ) );
		add_filter( 'woodev_marketplace_feed_directory', fn(): string => $this->directory . '/moved-uploads' );
		update_option( 'woodev_feed-test_' . Uninstaller::DELETE_DATA_SETTING, 'yes' );
		$reader_lock = $other_path . '/readers.lock';
		unlink( $reader_lock );
		mkdir( $reader_lock );
		try {
			Uninstaller::run( $wpdb, $base_schema, 'feed-test' );
			$this->fail( 'The broken reader lock should leave uninstall retryable.' );
		} catch ( \RuntimeException $error ) {
			$this->assertStringContainsString( 'lock', $error->getMessage() );
		}
		$this->assertSame( 'fixture erase', $this->request( $asset_urls[1] )[1] );
		$this->assertFileExists( $other_path . '/asset-' . basename( $asset_urls[1] ) );
		rmdir( $reader_lock );
		Uninstaller::run( $wpdb, $base_schema, 'feed-test' );
		$this->assertDirectoryDoesNotExist( $other_path );
		$this->assertSame( 404, $this->request( $asset_urls[1] )[0]->get_status() );
		$this->assertFileExists( $original );
		$this->assertFileExists( $foreign );
	}

	private function attachment( string $name ): int {
		wp_mkdir_p( $this->directory );
		$path = $this->directory . '/' . $name . '.png';
		file_put_contents( $path, 'fixture ' . $name );
		$id = wp_insert_attachment( [ 'post_title' => $name, 'post_mime_type' => 'image/png' ], $path );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	private function photo_variation( \WC_Product_Variable $parent, array $gallery ): \WC_Product_Variation {
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_status( 'publish' );
		$variation->set_regular_price( '17.25' );
		if ( version_compare( WC_VERSION, '11.3.0', '>=' ) ) {
			$variation->set_gallery_image_ids( $gallery );
		}
		$variation->save();
		if ( version_compare( WC_VERSION, '11.3.0', '<' ) ) {
			update_post_meta( $variation->get_id(), '_fixture_variation_gallery', $gallery );
		}
		return $variation;
	}

	public function test_ten_thousand_products_are_assembled_in_bounded_memory(): void {
		$account = $this->account( 'one' );
		$payload = str_repeat( 'x', 2048 );
		for ( $first = 1; $first <= 10_000; $first += 100 ) {
			$this->submit( $account, $first, $first + 99, $payload );
		}

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$before = memory_get_peak_usage();
		$start  = microtime( true );
		$steps  = 0;

		while ( [] !== $this->pending( $account ) ) {
			$this->assertLessThan( 4, ++$steps, 'Continuation uses the current queue-runner window.' );
			$this->assertSame( 'complete', $this->build( $account ) );
		}

		$runtime     = microtime( true ) - $start;
		$peak_growth = memory_get_peak_usage() - $before;
		$published   = $this->files( $account )->path( 'published' );
		$document    = new \XMLReader();
		$this->assertTrue( $document->open( $published ) );
		$count = 0;
		while ( $document->read() ) {
			if ( \XMLReader::ELEMENT === $document->nodeType && 'item' === $document->localName ) {
				++$count;
			}
		}
		$document->close();

		$this->assertSame( [], $this->pending( $account, true ) );
		$this->assertSame( 10_000, $count );
		$this->assertGreaterThan( 20_000_000, filesize( $published ) );
		$this->assertLessThan( 16 * 1024 * 1024, $peak_growth, 'The file must exceed the build peak-memory growth bound.' );
		$this->assertLessThan( 15.0, $runtime );
		fwrite( STDERR, sprintf( "\nAF1 build: %d items, %d file bytes, %d bytes of PHP peak-memory growth, %d Action Scheduler actions in %.3f seconds.\n", $count, filesize( $published ), $peak_growth, $steps, $runtime ) );
	}

	private function storage(): Feed_Storage {
		return new Feed_Storage( $GLOBALS['wpdb'], Uninstaller::option_prefix( 'feed-test' ) );
	}

	private function files( Account $account ): Feed_Files {
		return $this->storage()->files( $account->id() );
	}

	private function pending( Account $account, bool $watchdog = false ): array {
		return as_get_scheduled_actions(
			[
				'hook'   => 'woodev_feed_test_feed_build',
				'args'   => $watchdog ? [ $account->id(), 'watchdog' ] : [ $account->id() ],
				'group'  => 'woodev-feed-test',
				'status' => 'pending',
			],
			'ids'
		);
	}

	private function advance_backoff( Account $account ): void {
		$this->assertCount( 1, $this->pending( $account ) );
		$args = [ $account->id() ];
		$this->assertGreaterThan( time(), as_next_scheduled_action( 'woodev_feed_test_feed_build', $args, 'woodev-feed-test' ) );
		as_unschedule_all_actions( 'woodev_feed_test_feed_build', $args, 'woodev-feed-test' );
		$files        = $this->files( $account );
		$state        = $files->read( 'build.json' );
		$state['due'] = time();
		$files->write( 'build.json', $state );
		as_schedule_single_action( time(), 'woodev_feed_test_feed_build', $args, 'woodev-feed-test' );
	}

	private function account( string $cabinet ): Account {
		$id = $this->accounts->save( new Account( 0, $this->adapter->id(), 'AF1 test', true, [ 'cabinet' => $cabinet, 'token' => 'fake-token' ] ) );

		return $this->accounts->get( $id );
	}

	private function submit( Account $account, int $first, int $last, string $text = 'test' ): void {
		global $wpdb;

		$items = [];
		$id    = $account->id();
		$table = $this->schema->table_name( 'links', $wpdb->prefix );
		$this->fixture_links[ $id ] = $this->fixture_links[ $id ] ?? [];

		// Give the bulk assembly fixtures real post/link pairs without running thousands of product save hooks.
		$missing = array_diff( range( $first, $last ), array_keys( $this->fixture_links[ $id ] ) );
		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			$posts = implode( ', ', array_fill( 0, count( $chunk ), "('test','','','','','','product','publish')" ) );
			$this->assertSame( count( $chunk ), $wpdb->query( "INSERT INTO {$wpdb->posts} (post_title,post_content,post_excerpt,to_ping,pinged,post_content_filtered,post_type,post_status) VALUES {$posts}" ) );
			$post_id = (int) $wpdb->insert_id;
			$values  = [];
			foreach ( $chunk as $n ) {
				$values[] = $wpdb->prepare( '(%d,%d,%s,%s)', $id, $post_id++, 'offer-' . $n, 'offer' );
			}
			$values = implode( ', ', $values );
			$this->assertSame( count( $chunk ), $wpdb->query( "INSERT INTO {$table} (account_id,wc_product_id,offer_id,kind) VALUES {$values}" ) );
			$link_id = (int) $wpdb->insert_id;
			foreach ( $chunk as $n ) {
				$this->fixture_links[ $id ][ $n ] = $link_id++;
			}
		}

		for ( $n = $first; $n <= $last; ++$n ) {
			$items[ $this->fixture_links[ $id ][ $n ] ] = [ 'article' => 'offer-' . $n, 'item' => [ 'text' => $text ], 'price' => '17.25' ];
		}

		$gateway = $this->adapter->export_gateway();
		$gateway->receive_export_claim( $account, static function (): void {} );
		$this->assertSame( '', $gateway->submit( $account, $items, 'export_batch' ) );
	}

	private function build( Account $account ): string {
		$pending = $this->pending( $account );
		$this->assertNotEmpty( $pending );
		$id    = reset( $pending );
		$store = \ActionScheduler::store();
		$due   = $store->fetch_action( $id )->get_schedule()->get_date()->getTimestamp();
		$this->assertLessThanOrEqual( time(), $due );
		\ActionScheduler_QueueRunner::instance()->process_action( $id, 'AF1 test' );

		return $store->get_status( $id );
	}

	private function build_without_product_reads( Account $account, bool $rehydrates = false ): string {
		$woocommerce = WC();
		$factory     = $woocommerce->product_factory;
		$spy         = new class( $factory ) extends \WC_Product_Factory {
			public int $loads = 0;
			public int $assembly_loads = 0;

			private \WC_Product_Factory $original;

			public function __construct( \WC_Product_Factory $original ) {
				$this->original = $original;
			}

			public function get_product( $product_id = false, $deprecated = [] ) {
				++$this->loads;
				if ( in_array( Feed_Builder::class, array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'class' ), true ) ) {
					++$this->assembly_loads;
				}
				return $this->original->get_product( $product_id, $deprecated );
			}
		};

		$woocommerce->product_factory = $spy;
		try {
			$status = $this->build( $account );
		} finally {
			$woocommerce->product_factory = $factory;
		}

		$this->assertSame( 0, $spy->assembly_loads, 'Document assembly only reads stored snapshots.' );
		if ( $rehydrates ) {
			$this->assertGreaterThan( 0, $spy->loads, 'Lifecycle rehydration loads the product before assembly.' );
		} else {
			$this->assertSame( 0, $spy->loads );
		}
		return $status;
	}

	private function status( Account $account ): array {
		return $this->adapter->export_gateway()->feed_status( $account->id() );
	}

	private function url( Account $account ): string {
		return $this->status( $account )['url'];
	}

	private function fetch( Account $account, string $method = 'GET', ?string $token = null ): array {
		$url = $this->url( $account );
		if ( null !== $token ) {
			$url = substr( $url, 0, -64 ) . $token;
		}
		return $this->request( $url, $method );
	}

	private function request( string $url, string $method = 'GET' ): array {
		$route   = substr( $url, strlen( rest_url() ) - 1 );
		$request = new \WP_REST_Request( $method, $route );
		$request->set_header( 'User-Agent', 'AF1 test' );
		$response = $this->server->dispatch( $request );

		return [ $response, $this->serve_download( $request, $response ) ];
	}
}

final class Initial_Article_Fixture extends Fake_Export_Facts implements Initial_Offer_Id_Source {
	public function initial_offer_id( Account $account, \WC_Product $product ): ?string {
		$source = $account->setting( 'identity_source', 'sku' );
		$value  = 'woo' === $source ? (string) $product->get_id() : (string) $product->get_sku();

		return '' === $value ? null : $account->setting( 'identity_prefix', '' ) . $value;
	}
}

class Fake_File_Adapter extends Fake_Marketplace_Adapter implements Feed_Document, Detach_Warning, Product_Tab_Facts, Catalog_Value_Settings, Account_Catalog_Settings {

	public int $limit = 50_000;
	public int $byte_limit = 500_000_000;
	public bool $temporary_tail_failure = false;
	public bool $headerless = false;
	public string $custom_detach_warning = '';
	public bool $validate_selling_price = false;
	public ?Catalog_Schema $catalog_override = null;

	public function __construct( ?Feed_Export_Gateway $gateway = null, array $policies = [] ) {
		parent::__construct(
			null,
			$policies + [
				'capabilities'   => [ Capability::IMPORT_PRODUCTS ],
				'export_rules'   => [ new Required_Fields_Rule( false ), new class( $this ) implements Validation_Rule {
					private Fake_File_Adapter $adapter;

					public function __construct( Fake_File_Adapter $adapter ) {
						$this->adapter = $adapter;
					}

					public function check( \WC_Product $product, Mapping $mapping, Profile $profile, Validation_Context $context, Validation_Report $report ): Validation_Report {
						return $this->adapter->validate_selling_price ? ( new Selling_Price_Rule() )->check( $product, $mapping, $profile, $context, $report ) : $report;
					}
				} ],
				'export_gateway' => $gateway ?? new Fake_File_Gateway(),
				'export_facts'   => new class() extends Fake_Export_Facts implements Listing_Text_Settings {
					public function listing_text_settings( Account $account ): array {
						$text = Catalog_Value_Fields::account_value( $account, Fake_File_Adapter::listing_text_field() );

						return '' === $text ? [] : [
							'description_field' => 'Description',
							'blocks' => [ 'free_text' ],
							'free_text' => $text,
							'description_limit' => 7500,
						];
					}
				},
				'card_lifecycle' => new Scripted_Article_Lifecycle(),
			]
		);
	}

	public function id(): string {
		return 'af1test';
	}

	public function catalog_schema(): Catalog_Schema {
		return $this->catalog_override ?? parent::catalog_schema();
	}

	public function catalog_value_fields(): array {
		return [
			'Address' => Extension_Field::text( 'address', 'Address' ),
			'HiddenNote' => Extension_Field::text( 'hidden_note', 'Hidden note' ),
		];
	}

	public static function listing_text_field(): Extension_Field {
		return Extension_Field::text( 'listing_text', 'Listing description' );
	}

	public function account_catalog_fields(): array {
		return [ self::listing_text_field() ];
	}

	public function export_gateway(): Feed_Export_Gateway {
		return parent::export_gateway();
	}

	public function detach_warning(): string {
		return $this->custom_detach_warning;
	}

	public function card_url( Link_Record $link ): string {
		return '';
	}

	public function identifier_summary( Link_Record $link ): string {
		return '';
	}

	public function supports_oversize(): bool {
		return false;
	}

	public function feed_head( Account $account ): string {
		return $this->headerless ? '' : '<catalogue>';
	}

	public function feed_tail( Account $account ): string {
		if ( $this->temporary_tail_failure ) {
			throw new \RuntimeException( 'Temporary storage failure.' );
		}
		return $this->headerless ? '' : '</catalogue>';
	}

	public function feed_item( array $item, string $price ): string {
		return '<item price="' . $price . '">' . $item['text'] . '</item>';
	}

	public function feed_closed_item( array $item, string $price ): string {
		return '<closed><Id>' . ( $item['id'] ?? 'fixture' ) . '</Id><DateEnd>2000-01-01</DateEnd></closed>';
	}

	public function feed_content_type(): string {
		return 'application/xml';
	}

	public function feed_limits(): array {
		return [ 'items' => $this->limit, 'bytes' => $this->byte_limit ];
	}
}

class Fake_Local_Feed_Adapter extends Fake_File_Adapter implements Local_Feed_Publication {
	public bool $refuse_closure = false;

	public function feed_closed_item( array $item, string $price ): string {
		if ( $this->refuse_closure ) {
			throw new \LogicException( 'No verified closure for this local feed.' );
		}
		return parent::feed_closed_item( $item, $price );
	}


	public function id(): string {
		return 'af1local';
	}

	public function feed_listing_id_name(): string {
		return 'product_id';
	}

	public function stock_pusher(): \Woodev\Framework\Marketplace\Stock\Stock_Pusher {
		throw new \LogicException( 'Local publication must never read the stock pusher.' );
	}

	public function card_lifecycle(): \Woodev\Framework\Marketplace\Flows\Card_Lifecycle {
		throw new \LogicException( 'Local publication must never read the remote card lifecycle.' );
	}

	public function link_resolver(): \Woodev\Framework\Marketplace\Flows\Link_Resolver {
		throw new \LogicException( 'Local publication must never look up remote links.' );
	}

	public function catalog_refresher(): \Woodev\Framework\Marketplace\Flows\Catalog_Refresher {
		throw new \LogicException( 'Local publication must never refresh remote catalogue data.' );
	}
}

class Fake_Feed_Admission_Adapter extends Fake_Local_Feed_Adapter implements Feed_Admission {
	public const REFUSAL = 'Confirm the terms in Tools for this seller.';

	public function feed_admission_refusal( Account $account ): ?string {
		$seller = $account->setting( 'fixture_seller' );
		return is_int( $seller ) && $seller > 0 && $seller === $account->setting( 'fixture_ack' ) ? null : self::REFUSAL;
	}
}

final class Fake_Listing_Takeover_Adapter extends Fake_Feed_Admission_Adapter implements Listing_Takeover {
	public function settings_descriptor(): \Woodev\Framework\Marketplace\Settings\Settings_Descriptor {
		return new Fake_Listing_Descriptor( $this->credential_fields(), 'Local feed test' );
	}

	public function listing_takeover_warning( Account $account ): ?string {
		return null;
	}
}

class Fake_File_Gateway extends Feed_Export_Gateway {
	public int $builds = 0;
	public string $fallback_price = '17.25';
	public bool $capture_catalog = false;

	protected function build_feed_item( Link_Record $link, \WC_Product $product, Mapping $mapping, array $overrides, Profile $profile, Validation_Context $context ): array {
		++$this->builds;
		$name = $product->get_name();
		$description = $mapping->source_for( 'Description' );
		$text = null !== $description ? $description->value() : $name;
		$item = [ 'text' => 'invalid snapshot' === $name ? NAN : $text, 'id' => $link->offer_id() ];
		if ( $this->capture_catalog ) {
			$item['catalog'] = [
				'address' => $mapping->source_for( 'Address' ) ? $mapping->source_for( 'Address' )->value() : null,
				'hidden_source' => null !== $mapping->source_for( 'HiddenNote' ),
				'hidden_override' => array_key_exists( 'HiddenNote', $overrides ),
			];
		}
		return [
			'item'  => $item,
			'price' => 'invalid price' === $name ? '' : $this->fallback_price,
		];
	}
}

class Fake_Asset_Adapter extends Fake_File_Adapter implements Feed_Item_Assets {
	public bool $pause_next_fragment = false;

	public function __construct() {
		parent::__construct( new Fake_Asset_Gateway() );
	}

	public function feed_item_assets( array $item ): array {
		return [ 'attachment_ids' => $item['attachments'], 'asset_ids' => $item['assets'] ];
	}

	public function feed_item( array $item, string $price ): string {
		if ( $this->pause_next_fragment ) {
			$this->pause_next_fragment = false;
			usleep( 4_050_000 ); // Cross the builder's four-second step budget after writing the first item.
		}
		return parent::feed_item( $item, $price ) . $this->photos( $item );
	}

	public function feed_closed_item( array $item, string $price ): string {
		return parent::feed_closed_item( $item, $price ) . $this->photos( $item );
	}

	private function photos( array $item ): string {
		return implode( '', array_map( static fn( string $url ): string => '<Image>' . htmlspecialchars( $url, ENT_XML1 ) . '</Image>', $item['urls'] ) );
	}
}

final class Fake_Exposure_Adapter extends Fake_File_Adapter implements Tracks_Feed_Exposure {
	public bool $pause_next_fragment = false;

	public function feed_item( array $item, string $price ): string {
		if ( $this->pause_next_fragment ) {
			$this->pause_next_fragment = false;
			usleep( 4_050_000 );
		}
		return parent::feed_item( $item, $price );
	}
}

final class Fake_Exposure_Asset_Adapter extends Fake_Asset_Adapter implements Tracks_Feed_Exposure {}

final class Fake_Asset_Gateway extends Fake_File_Gateway {
	public array $products_built = [];
	public int $refuse_product = 0;
	public int $change_after_stage = 0;

	protected function build_feed_item( Link_Record $link, \WC_Product $product, Mapping $mapping, array $overrides, Profile $profile, Validation_Context $context ): array {
		$this->products_built[] = $product->get_id();
		if ( $this->refuse_product === $product->get_id() ) {
			throw new \InvalidArgumentException( 'Cannot rebuild fixture media.' );
		}

		$result = parent::build_feed_item( $link, $product, $mapping, $overrides, $profile, $context );
		$ids = $product->get_gallery_image_ids();
		if ( $product->is_type( 'variation' ) ) {
			if ( version_compare( WC_VERSION, '11.3.0', '<' ) ) {
				$ids = (array) get_post_meta( $product->get_id(), '_fixture_variation_gallery', true );
			}
			$ids = [] === $ids ? wc_get_product( $product->get_parent_id() )->get_gallery_image_ids() : $ids;
		}

		$assets = [];
		$urls   = [];
		foreach ( $ids as $id ) {
			$source = get_attached_file( $id );
			if ( ! $source || ! is_file( $source ) ) {
				continue;
			}
			$asset = $this->feed_assets()->stage(
				'png',
				static function ( string $target ) use ( $source ): void {
					if ( ! copy( $source, $target ) ) {
						throw new \RuntimeException( 'Cannot copy fixture media.' );
					}
				}
			);
			$assets[] = $asset->id();
			$urls[] = $asset->url();
			if ( $this->change_after_stage === $id ) {
				$this->change_after_stage = 0;
				file_put_contents( $source, 'raced bytes' );
				do_action( 'woodev_marketplace_feed_attachment_changed', $id );
			}
		}

		$result['item'] += [ 'attachments' => $ids, 'assets' => $assets, 'urls' => $urls ];
		return $result;
	}
}
