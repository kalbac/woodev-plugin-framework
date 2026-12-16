<?php
/**
 * Plugin Name: AF3 offline browser fixture
 *
 * @package Woodev\Tests
 */

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Pages\Feed\Feed_Page_Module;
use Woodev\Framework\Marketplace\Admin\Pages\Feed\Local_Feed_Page;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Uninstaller;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Framework\Marketplace\Marketplace_Plugin;
use Woodev\Framework\Marketplace\Admin\Pages\Feed\Load_Now;
use Woodev\Framework\Marketplace\Catalog\Export_Validator;
use Woodev\Framework\Marketplace\Catalog\Mapping;
use Woodev\Framework\Marketplace\Catalog\Profile;
use Woodev\Framework\Marketplace\Catalog\Validation_Context;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Pinned_Offer_Id;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Mapping_Store;
use Woodev\Framework\Marketplace\Data\Wpdb_Profile_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Builder;
use Woodev\Framework\Marketplace\Feed\Feed_Export_Gateway;
use Woodev\Framework\Marketplace\Feed\Feed_Lifecycle;
use Woodev\Framework\Marketplace\Feed\Feed_Publication;
use Woodev\Framework\Marketplace\Flows\Export_Context_Builder;
use Woodev\Framework\Marketplace\Flows\Link_Context_Resolver;
use Woodev\Framework\Marketplace\Jobs\Account_Pause;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Framework\Marketplace\Jobs\License_Gate;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;

$af3_mu_fixture = defined( 'WPMU_PLUGIN_DIR' ) && __DIR__ === WPMU_PLUGIN_DIR;
if ( $af3_mu_fixture ) {
	if ( 'local' !== wp_get_environment_type() ) {
		return;
	}
	require_once __DIR__ . '/vendor/autoload.php';
}

final class AF3_Fixture_Gateway extends Feed_Export_Gateway {
	protected function build_feed_item( Link_Record $link, WC_Product $product, Mapping $mapping, array $overrides, Profile $profile, Validation_Context $context ): array {
		throw new LogicException( 'The fixture renders saved items only.' );
	}
}

final class AF3_Fixture_Adapter extends Fake_Marketplace_Adapter implements Local_Feed_Page, Load_Now {

	public function export_gateway(): AF3_Fixture_Gateway {
		return new AF3_Fixture_Gateway();
	}

	public function load_now_revision( Account $account ): ?string {
		return 101 === $account->id() && false === get_option( 'af3_fixture_load_101' ) ? 'load-fixture-101' : null;
	}

	public function confirm_load_now( Account $account, string $revision ): bool {
		return $revision === $this->load_now_revision( $account ) && add_option( 'af3_fixture_load_101', 'accepted', '', false );
	}

	public function local_feed_snapshot( Account $account ): array {
		return (array) $account->setting( 'fixture_autoload', [] );
	}

	public function feed_head( Account $account ): string {
		return '<catalogue>';
	}

	public function feed_tail( Account $account ): string {
		return '</catalogue>';
	}

	public function feed_item( array $item, string $price ): string {
		return '<offer/>';
	}

	public function feed_closed_item( array $item, string $price ): string {
		return '<offer closed="true"/>';
	}

	public function feed_content_type(): string {
		return 'application/xml';
	}

	public function feed_limits(): array {
		return [ 'bytes' => 1000, 'items' => 15 ];
	}
}

final class AF3_Fixture_Plugin extends Marketplace_Plugin {

	private Marketplace_Adapter $adapter;

	/** The local write policy used by the browser and REST tests. */
	public bool $allow_writes = true;

	public function __construct( string $id, Marketplace_Adapter $adapter ) {
		$this->adapter = $adapter;
		parent::__construct( $id, '1.0.0' );
	}

	public function get_marketplace_adapter(): Marketplace_Adapter {
		return $this->adapter;
	}

	public function get_plugin_name(): string {
		return $this->adapter instanceof Local_Feed_Page ? 'Авито · демо' : 'Маркетплейс · демо';
	}

	protected function get_marketplace_menu(): array {
		return [ 'id' => $this->get_id(), 'title' => $this->get_plugin_name() ];
	}

	protected function get_file(): string {
		return __FILE__;
	}

	public function get_settings_providers(): array {
		return [];
	}

	/** Wires the admin endpoints without registering the public feed or jobs. */
	public function register_marketplace_flows(): void {
		global $wpdb;
		$accounts = $this->get_account_store();
		$gateway  = null;
		if ( $this->adapter instanceof AF3_Fixture_Adapter && method_exists( Feed_Export_Gateway::class, 'confirm_held_feed' ) ) {
			$adapter = $this->adapter;
			$schema  = new Schema( $adapter->id() );
			$table   = static fn( string $name ): string => $schema->table_name( $name, $wpdb->prefix );
			$items   = new Feed_Item_Store( $wpdb, $table( 'feed_items' ) );
			$links   = new Wpdb_Link_Store( $wpdb, $table( 'links' ), $table( 'link_ids' ) );
			$context = new Export_Context_Builder(
				new Link_Context_Resolver( $links, new Wpdb_Mapping_Store( $wpdb, $table( 'mappings' ), $table( 'mapping_terms' ) ) ),
				new Wpdb_Profile_Store( $wpdb, $table( 'profiles' ), Wpdb_Profile_Store::price_changed_action( $adapter->id() ) ),
				$links,
				$adapter->export_facts(),
				$adapter->article_policy(),
				new Pinned_Offer_Id( $adapter->id(), $adapter->article_policy() )
			);
			$gateway = $adapter->export_gateway();
			$gateway->connect( new Feed_Publication(
				$adapter->id(),
				new Job_Names( $this->get_id() ),
				$accounts,
				new Job_Gate( $accounts, License_Gate::for_plugin( $this ), Account_Pause::over( $accounts, $adapter->error_classifier() ) ),
				$items,
				new Feed_Storage( $wpdb, Uninstaller::option_prefix( $this->get_id() ) ),
				$adapter,
				$links,
				new Feed_Lifecycle( $items, $links, [ $table( 'links' ), $table( 'link_ids' ), 'listing' ], $context, new Export_Validator( [] ), $gateway ),
				[ $this, 'log_error' ]
			) );
		}
		Feed_Page_Module::register( $this, $accounts, $wpdb, fn( Account $account ): bool => $this->allow_writes && ! $account->setting( 'fixture_write_denied', false ), $gateway );
	}

	/** Run once with WP-CLI. All rows and files are synthetic. */
	public function seed( self $other, bool $deny_writes = false ): void {
		global $wpdb;
		$id     = $this->adapter->id();
		$schema = new Schema( $id, $this->adapter instanceof Local_Feed_Page );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() ) );

		$foreign = $other->get_marketplace_adapter();
		$foreign_schema = new Schema( $foreign->id() );
		$foreign_table  = $foreign_schema->table_name( 'accounts', $wpdb->prefix );
		dbDelta( $foreign_schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() )[ $foreign_table ] );
		$other->get_account_store()->save( new Account( 103, $foreign->id(), 'Другой магазин', true, [ $foreign->credential_fields()->identifier() => 'fixture-foreign' ] ) );

		delete_option( 'af3_fixture_load_101' );
		$store = $this->get_account_store();
		$field = $this->adapter->credential_fields()->identifier();
		$store->save( new Account( 101, $id, 'Демо · мебель', true, [ $field => 'fixture-furniture' ], null, [
			'fixture_write_denied' => $deny_writes,
			'fixture_autoload' => [
				'profile'        => 'Включён, адрес файла совпадает',
				'foreign_link'   => 'https://other.invalid/catalogue.xml',
				'schedule'       => [ 'Пн, Ср, Пт · 09:00 · до 80 объявлений', 'Вт, Чт · 14:00 · до 40 объявлений' ],
				'last_load'      => '15.12.2026 09:00 · принято 74, с ошибками 2',
				'reconciliation' => [ [ 'article' => 'DEMO-LAMP-08', 'status' => 'Объявление отсутствует в последнем отчёте' ] ],
			],
		] ) );
		$store->save( new Account( 102, $id, 'Демо · текстиль', false, [ $field => 'fixture-textile' ], null, [
			'fixture_autoload' => [ 'profile' => 'Выключен' ],
		] ) );

		$store->save( new Account( 104, $id, 'Демо · без загрузки', true, [ $field => 'fixture-unavailable' ] ) );

		$table = $schema->table_name( 'feed_items', $wpdb->prefix );
		$wpdb->delete( $table, [ 'account_id' => 101 ] );
		$wpdb->insert( $table, [ 'account_id' => 101, 'article' => 'DEMO-CHAIR-17', 'article_hash' => hash( 'sha256', 'DEMO-CHAIR-17' ), 'link_id' => 1000, 'price' => '0', 'item' => '{}', 'removed_at' => 1797321600, 'removed_reason' => 'category_excluded' ] );

		$storage = new Feed_Storage( $wpdb, Uninstaller::option_prefix( $this->get_id() ) );
		$files   = $storage->files( 101, true );
		$has_hold = method_exists( Feed_Export_Gateway::class, 'confirm_held_feed' );
		if ( $has_hold ) {
			for ( $i = 1; $i <= 10; ++$i ) {
				$article = 'DEMO-FEED-' . $i;
				$wpdb->insert( $table, [ 'account_id' => 101, 'article' => $article, 'article_hash' => hash( 'sha256', $article ), 'link_id' => 1000 + $i, 'price' => '10', 'item' => '{}' ] );
			}
		}
		$files->with_build_lock( function () use ( $files, $has_hold, $store, $wpdb, $table ): void {
			file_put_contents( $files->path( 'published' ), '<catalogue>' . str_repeat( '<offer/>', 100 ) . '</catalogue>' );
			touch( $files->path( 'published' ), 1797408000 );
			$files->write( 'build.json', [ 'error' => 'В последней сборке не прошёл проверку артикул DEMO-TABLE-03.' ] );
			$fetches = [];
			for ( $i = 0; $i < 13; ++$i ) {
				$fetches[] = [
					'time' => 1797408000 + $i * HOUR_IN_SECONDS, 'agent' => 'DemoAutoload/1.0',
					'code' => 200, 'bytes' => 28492 + 25 * $i,
				];
			}
			$files->write( 'fetches.json', $fetches );
			if ( $has_hold ) {
				$files->record_legacy_count( $files->xml_inode( 'published' ), 100 );
				$state = [ 'closure_marker' => 1797321600 ];
				( new Feed_Builder( new Feed_Item_Store( $wpdb, $table ), $this->adapter ) )->step( $store->get( 101 ), $files, $state );
				if ( 90 !== ( $state['hold']['removed'] ?? null ) ) {
					throw new LogicException( 'The real AF2e builder did not hold the fixture candidate.' );
				}
			}
		} );
	}
}

if ( ! $af3_mu_fixture ) {
	return;
}

add_action( 'plugins_loaded', static function (): void {
	$GLOBALS['af3_fixture'] = new AF3_Fixture_Plugin( 'af3-demo', new AF3_Fixture_Adapter( null, [ 'id' => 'af3demo' ] ) );
	$GLOBALS['af3_fixture_without'] = new AF3_Fixture_Plugin( 'af3-without', new Fake_Marketplace_Adapter( null, [ 'id' => 'af3other' ] ) );
}, 20 );

// Fail any AF3 read that attempts to use the WordPress HTTP client.
add_filter( 'rest_request_before_callbacks', static function ( $response, $handler, WP_REST_Request $request ) {
	if ( 0 === strpos( $request->get_route(), '/woodev/v1/admin/marketplace/af3-demo/feed' ) ) {
		add_filter( 'pre_http_request', static function () {
			throw new LogicException( 'An AF3 fixture request attempted a remote call.' );
		} );
	}
	return $response;
}, 10, 3 );
