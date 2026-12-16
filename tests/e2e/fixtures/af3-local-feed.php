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
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	return;
}

require_once __DIR__ . '/vendor/autoload.php';

final class AF3_Fixture_Adapter extends Fake_Marketplace_Adapter implements Local_Feed_Page {

	public function local_feed_snapshot( Account $account ): array {
		return (array) $account->setting( 'fixture_autoload', [] );
	}

	public function feed_head( Account $account ): string {
		throw new LogicException( 'The browser fixture must never build a file.' );
	}

	public function feed_tail( Account $account ): string {
		throw new LogicException( 'The browser fixture must never build a file.' );
	}

	public function feed_item( array $item, string $price ): string {
		throw new LogicException( 'The browser fixture must never render an item.' );
	}

	public function feed_closed_item( array $item, string $price ): string {
		throw new LogicException( 'The browser fixture must never render an item.' );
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

	/** Only the admin GET is wired in this fixture. */
	public function register_marketplace_flows(): void {
		global $wpdb;
		Feed_Page_Module::register( $this, $this->get_account_store(), $wpdb );
	}

	/** Run once with WP-CLI. All rows and files are synthetic. */
	public function seed( self $other ): void {
		global $wpdb;
		$id     = $this->adapter->id();
		$schema = new Schema( $id );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() ) );

		$foreign = $other->get_marketplace_adapter();
		$foreign_schema = new Schema( $foreign->id() );
		$foreign_table  = $foreign_schema->table_name( 'accounts', $wpdb->prefix );
		dbDelta( $foreign_schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() )[ $foreign_table ] );
		$other->get_account_store()->save( new Account( 103, $foreign->id(), 'Другой магазин', true, [ $foreign->credential_fields()->identifier() => 'fixture-foreign' ] ) );

		$store = $this->get_account_store();
		$field = $this->adapter->credential_fields()->identifier();
		$store->save( new Account( 101, $id, 'Демо · мебель', true, [ $field => 'fixture-furniture' ], null, [
			'fixture_autoload' => [
				'profile'        => 'Включён, адрес файла совпадает',
				'schedule'       => [ 'Пн, Ср, Пт · 09:00 · до 80 объявлений', 'Вт, Чт · 14:00 · до 40 объявлений' ],
				'last_load'      => '15.12.2026 09:00 · принято 74, с ошибками 2',
				'reconciliation' => [ [ 'article' => 'DEMO-LAMP-08', 'status' => 'Объявление отсутствует в последнем отчёте' ] ],
			],
		] ) );
		$store->save( new Account( 102, $id, 'Демо · текстиль', false, [ $field => 'fixture-textile' ], null, [
			'fixture_autoload' => [ 'profile' => 'Выключен' ],
		] ) );

		$table = $schema->table_name( 'feed_items', $wpdb->prefix );
		$wpdb->delete( $table, [ 'account_id' => 101, 'article' => 'DEMO-CHAIR-17' ] );
		$wpdb->insert( $table, [ 'account_id' => 101, 'article' => 'DEMO-CHAIR-17', 'item' => '{}', 'removed_at' => 1797321600, 'removed_reason' => 'category_excluded' ] );

		$storage = new Feed_Storage( $wpdb, Uninstaller::option_prefix( $this->get_id() ) );
		$files   = $storage->files( 101, true );
		$files->with_build_lock( static function () use ( $files ): void {
			file_put_contents( $files->path( 'published' ), '<catalogue />' );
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
		} );
	}
}

add_action( 'plugins_loaded', static function (): void {
	$GLOBALS['af3_fixture'] = new AF3_Fixture_Plugin( 'af3-demo', new AF3_Fixture_Adapter( null, [ 'id' => 'af3demo' ] ) );
	$GLOBALS['af3_fixture_without'] = new AF3_Fixture_Plugin( 'af3-without', new Fake_Marketplace_Adapter( null, [ 'id' => 'af3other' ] ) );
}, 20 );

// Fail any AF3 read that attempts to use the WordPress HTTP client.
add_filter( 'rest_request_before_callbacks', static function ( $response, $handler, WP_REST_Request $request ) {
	if ( '/woodev/v1/admin/marketplace/af3-demo/feed' === $request->get_route() ) {
		add_filter( 'pre_http_request', static function () {
			throw new LogicException( 'An AF3 GET attempted a remote request.' );
		} );
	}
	return $response;
}, 10, 3 );
