<?php
/**
 * Catalogue file publication with a fake marketplace and real WordPress, MariaDB and filesystem.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Secret_Cipher;
use Woodev\Framework\Marketplace\Capabilities\Capability;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Catalog\Profile;
use Woodev\Framework\Marketplace\Catalog\Validation_Context;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Document;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Gateway;
use Woodev\Framework\Marketplace\Flow_Wiring;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Ledger\Wpdb_Task_Ledger;
use Woodev\Tests\Integration\TestCase;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Article_Lifecycle;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;

class FeedPublicationTest extends TestCase {

	private string $directory;
	private Schema $schema;
	private Fake_File_Adapter $adapter;
	private Wpdb_Account_Store $accounts;
	private \WP_REST_Server $server;
	private bool $licensed = true;

	protected function setUp(): void {
		global $wpdb, $wp_rest_server;

		$this->directory = sys_get_temp_dir() . '/framework-af1-test-' . bin2hex( random_bytes( 8 ) );
		$this->adapter   = new Fake_File_Adapter();
		$this->schema    = new Schema( $this->adapter->id(), true );

		// Make real tables before WP_UnitTestCase starts its transaction.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( array_values( $this->schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() ) ) );
		parent::setUp();

		$directory = $this->directory;
		add_filter( 'woodev_marketplace_feed_directory', static fn(): string => $directory );
		add_filter( 'woodev_feed_test_feed_build_pause', '__return_zero' );
		$this->accounts = Wpdb_Account_Store::for_adapter( $wpdb, $this->schema->table_name( 'accounts', $wpdb->prefix ), new Secret_Cipher( 'feed-test-salt' ), $this->adapter );

		Flow_Wiring::forget();
		( new Flow_Wiring(
			'feed-test',
			$this->adapter,
			$this->accounts,
			$wpdb,
			$wpdb->prefix,
			new License_Gate( fn(): bool => $this->licensed ),
			static function (): void {},
			static function (): void {}
		) )->register();

		$wp_rest_server = null;
		$this->server   = rest_get_server();
	}

	protected function tearDown(): void {
		global $wpdb, $wp_rest_server;

		$wp_rest_server = null;
		Flow_Wiring::forget();
		parent::tearDown();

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

		[ $response, $body ] = $this->fetch( $account );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'application/xml', $response->get_headers()['Content-Type'] );
		$this->assertSame( '<catalogue><item price="17.25">test</item></catalogue>', $body );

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

	public function test_interruption_and_item_changes_retain_the_previous_complete_file(): void {
		$account = $this->account( 'one' );
		$this->submit( $account, 1, 1 );
		$this->build( $account );
		$old = $this->fetch( $account )[1];

		$this->submit( $account, 2, 400 );
		$this->build( $account );
		$this->assertSame( $old, $this->fetch( $account )[1] );

		// Simulate a process killed after a partial append and before writing its checkpoint.
		$draft = glob( $this->directory . '/woodev-feed-*/building' )[0];
		file_put_contents( $draft, '<torn', FILE_APPEND );
		$this->build( $account );
		$this->assertSame( $old, $this->fetch( $account )[1] );
		$this->build( $account );
		$body = $this->fetch( $account )[1];
		$this->assertSame( 400, substr_count( $body, '<item ' ) );
		$this->assertStringNotContainsString( '<torn', $body );

		$this->submit( $account, 401, 401 );
		$this->build( $account );
		$this->submit( $account, 1, 1, 'updated' );
		for ( $i = 0; $i < 3; ++$i ) {
			$this->build( $account );
		}

		$new = $this->fetch( $account )[1];
		$this->assertSame( 401, substr_count( $new, '<item ' ) );
		$this->assertSame( 1, substr_count( $new, '>updated</item>' ) );
	}

	public function test_a_limit_failure_keeps_the_file_and_reports_the_error(): void {
		$account = $this->account( 'one' );
		$this->submit( $account, 1, 1 );
		$this->build( $account );
		$old = $this->fetch( $account )[1];

		$this->submit( $account, 2, 2 );
		$this->adapter->limit = 1;
		try {
			$this->build( $account );
			$this->fail( 'The build should report the limit failure.' );
		} catch ( \LengthException $error ) {
			$this->assertStringContainsString( 'item limit', $error->getMessage() );
		}

		$this->assertSame( $old, $this->fetch( $account )[1] );
		$this->assertStringContainsString( 'item limit', $this->status( $account )['error'] );
		$this->adapter->limit      = 50_000;
		$this->adapter->byte_limit = strlen( $old ) + strlen( '<item price="17.25">test</item>' ) - 1;
		do_action( 'woodev_feed_test_feed_daily' );
		try {
			$this->build( $account );
			$this->fail( 'The whole-document byte limit should include the tail.' );
		} catch ( \LengthException $error ) {
			$this->assertStringContainsString( 'byte limit', $error->getMessage() );
		}
		$this->assertSame( $old, $this->fetch( $account )[1] );

		$this->adapter->byte_limit = 500_000_000;
		$this->licensed            = false;
		do_action( 'woodev_feed_test_feed_daily' );
		$this->build( $account );
		$this->assertSame( $old, $this->fetch( $account )[1] );

		$this->licensed = true;
		$this->build( $account );
		$this->assertSame( 2, substr_count( $this->fetch( $account )[1], '<item ' ) );
		$this->assertSame( '', $this->status( $account )['error'] );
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

		for ( $step = 0; $step <= 50; ++$step ) {
			$this->build( $account );
		}

		$peak_growth = memory_get_peak_usage() - $before;
		$published   = glob( $this->directory . '/woodev-feed-*/published' )[0];
		$document    = new \XMLReader();
		$this->assertTrue( $document->open( $published ) );
		$count = 0;
		while ( $document->read() ) {
			if ( \XMLReader::ELEMENT === $document->nodeType && 'item' === $document->localName ) {
				++$count;
			}
		}
		$document->close();

		$this->assertSame( 10_000, $count );
		$this->assertGreaterThan( 20_000_000, filesize( $published ) );
		$this->assertLessThan( 16 * 1024 * 1024, $peak_growth, 'The file must exceed the build peak-memory growth bound.' );
		fwrite( STDERR, sprintf( "\nAF1 build: %d items, %d file bytes, %d bytes of PHP peak-memory growth.\n", $count, filesize( $published ), $peak_growth ) );
	}

	private function account( string $cabinet ): Account {
		$id = $this->accounts->save( new Account( 0, $this->adapter->id(), 'AF1 test', true, [ 'cabinet' => $cabinet, 'token' => 'fake-token' ] ) );

		return $this->accounts->get( $id );
	}

	private function submit( Account $account, int $first, int $last, string $text = 'test' ): void {
		$items = [];
		for ( $n = $first; $n <= $last; ++$n ) {
			$items[ $n ] = [ 'article' => 'offer-' . $n, 'item' => [ 'text' => $text ], 'price' => '17.25' ];
		}

		$gateway = $this->adapter->export_gateway();
		$gateway->receive_export_claim( $account, static function (): void {} );
		$this->assertSame( '', $gateway->submit( $account, $items, 'export_batch' ) );
	}

	private function build( Account $account ): void {
		do_action( 'woodev_feed_test_feed_build', $account->id() );
	}

	private function status( Account $account ): array {
		return $this->adapter->export_gateway()->feed_status( $account->id() );
	}

	private function url( Account $account ): string {
		return $this->status( $account )['url'];
	}

	private function fetch( Account $account, string $method = 'GET', ?string $token = null ): array {
		$route = substr( $this->url( $account ), strlen( rest_url() ) - 1 );
		if ( null !== $token ) {
			$route = substr( $route, 0, -64 ) . $token;
		}
		$request = new \WP_REST_Request( $method, $route );
		$request->set_header( 'User-Agent', 'AF1 test' );
		$response = $this->server->dispatch( $request );

		ob_start();
		try {
			apply_filters( 'rest_pre_serve_request', false, $response, $request, $this->server );
			$body = ob_get_contents();
		} finally {
			ob_end_clean();
		}

		return [ $response, $body ];
	}
}

final class Fake_File_Adapter extends Fake_Marketplace_Adapter implements Feed_Document {

	public int $limit = 50_000;
	public int $byte_limit = 500_000_000;

	public function __construct() {
		parent::__construct(
			null,
			[
				'capabilities'   => [ Capability::IMPORT_PRODUCTS ],
				'export_rules'   => [],
				'export_gateway' => new Fake_File_Gateway(),
				'card_lifecycle' => new Scripted_Article_Lifecycle(),
			]
		);
	}

	public function id(): string {
		return 'af1test';
	}

	public function export_gateway(): Feed_Export_Gateway {
		return parent::export_gateway();
	}

	public function feed_head( Account $account ): string {
		return '<catalogue>';
	}

	public function feed_tail( Account $account ): string {
		return '</catalogue>';
	}

	public function feed_item( array $item, string $price ): string {
		return '<item price="' . $price . '">' . $item['text'] . '</item>';
	}

	public function feed_closed_item( array $item, string $price ): string {
		return '';
	}

	public function feed_content_type(): string {
		return 'application/xml';
	}

	public function feed_limits(): array {
		return [ 'items' => $this->limit, 'bytes' => $this->byte_limit ];
	}
}

final class Fake_File_Gateway extends Feed_Export_Gateway {

	protected function build_feed_item( Link_Record $link, \WC_Product $product, Mapping $mapping, array $overrides, Profile $profile, Validation_Context $context ): array {
		return [ 'item' => [ 'text' => $product->get_name() ], 'price' => '17.25' ];
	}
}
