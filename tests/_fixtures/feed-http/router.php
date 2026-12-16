<?php
/**
 * Local HTTP fixture using WordPress's actual REST serving path.
 *
 * The disposable wp-config.php must define WOODEV_FEED_HTTP_FIXTURE to
 * the absolute, writable fixture directory. No production setup uses it.
 */

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Credential_Fields;
use Woodev\Framework\Marketplace\Account\Secret_Cipher;
use Woodev\Framework\Marketplace\Data\Feed_Item_Store;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Feed\Feed_Address;
use Woodev\Framework\Marketplace\Feed\Feed_Builder;
use Woodev\Framework\Marketplace\Feed\Feed_Document;
use Woodev\Framework\Marketplace\Feed\Feed_References;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Framework\Marketplace\Feed\Tracks_Feed_Exposure;

if ( ! in_array( PHP_SAPI, [ 'cli', 'cli-server' ], true ) ) {
	exit( 1 );
}

$fixture_action = $argv[1] ?? '';
if ( 'install' === $fixture_action && 'cli' === PHP_SAPI ) {
	define( 'WP_INSTALLING', true );
}
require_once rtrim( getenv( 'WOODEV_FEED_HTTP_WP' ), '/' ) . '/wp-load.php';
if ( ! defined( 'WOODEV_FEED_HTTP_FIXTURE' ) ) {
	exit( 1 );
}
require_once dirname( __DIR__, 3 ) . '/vendor/autoload.php';

$schema = new Schema( 'ap5http', true );
$items_table = $schema->table_name( 'feed_items', $wpdb->prefix );
$refs = new Feed_References( $wpdb, $schema->table_name( 'feed_refs', $wpdb->prefix ), $items_table );
$items = new Feed_Item_Store( $wpdb, $items_table );
$accounts = new Wpdb_Account_Store(
	$wpdb,
	$schema->table_name( 'accounts', $wpdb->prefix ),
	new Secret_Cipher( 'fixture-salt' ),
	'ap5http',
	new Credential_Fields( 'shop', [ 'key' ] )
);
$storage = new Feed_Storage( $wpdb, 'ap5_http_' );
add_filter( 'upload_dir', static function ( array $dir ): array {
	$dir['basedir'] = WOODEV_FEED_HTTP_FIXTURE;
	return $dir;
} );
class Feed_HTTP_Document implements Feed_Document {
	public bool $fail = false;

	public function feed_head( Account $account ): string { return '<catalogue>'; }
	public function feed_tail( Account $account ): string {
		if ( $this->fail ) {
			throw new RuntimeException( 'fixture tail failure' );
		}
		return '</catalogue>';
	}
	public function feed_item( array $item, string $price ): string { return '<item>' . $item['body'] . '</item>'; }
	public function feed_closed_item( array $item, string $price ): string { return '<closed/>'; }
	public function feed_content_type(): string { return 'application/xml'; }
	public function feed_limits(): array { return [ 'items' => 50, 'bytes' => 10_000_000 ]; }
}

final class Tracked_Feed_HTTP_Document extends Feed_HTTP_Document implements Tracks_Feed_Exposure {}

$document = new Tracked_Feed_HTTP_Document();
$address = new Feed_Address( 'ap5-http', $storage, $accounts, $document, static function ( string $error ): void {
	error_log( $error );
}, $refs );

if ( 'cli' === PHP_SAPI ) {
	if ( 'install' === $fixture_action ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		add_filter( 'pre_wp_mail', '__return_true' );
		wp_install( 'Offline feed fixture', 'fixture-admin', 'fixture@example.org', false, '', 'fixture-password' );
		dbDelta( $schema->statements( $wpdb->prefix, $wpdb->get_charset_collate() ) );
		exit;
	}

	if ( in_array( $fixture_action, [ 'publish', 'opt-out', 'fail-opt-out' ], true ) ) {
		if ( 'publish' === $fixture_action ) {
			$id = $accounts->save( new Account( 0, 'ap5http', 'fixture', true, [ 'shop' => uniqid( 'fixture-', true ), 'key' => 'offline' ] ) );
			$bytes = (int) $argv[2];
		} else {
			$id = (int) $argv[2];
			$bytes = (int) $argv[3];
			$document = new Feed_HTTP_Document();
			$document->fail = 'fail-opt-out' === $fixture_action;
		}

		$files = $storage->files( $id, true );
		try {
			$files->with_build_lock( static function () use ( $accounts, $bytes, $document, $files, $id, $items, $refs ): void {
				$items->put( $id, [ 1 => [ 'article' => 'offer', 'item' => [ 'body' => str_repeat( 'x', $bytes ) ], 'price' => '10.00' ] ], static function (): void {} );
				$state = [];
				( new Feed_Builder( $items, $document, $refs ) )->step( $accounts->get( $id ), $files, $state );
			} );
			if ( $document->fail ) {
				throw new LogicException( 'Expected the fixture build to fail.' );
			}
		} catch ( RuntimeException $error ) {
			if ( ! $document->fail || 'fixture tail failure' !== $error->getMessage() ) {
				throw $error;
			}
		}

		echo wp_json_encode( [ 'id' => $id, 'url' => $address->url( $id, $storage->token( $id ) ) ] );
		exit;
	}
	exit( 1 );
}

$address->register();
if ( isset( $_GET['stamp'] ) ) {
	wp_send_json( $refs->first_served_at( (int) $_GET['stamp'], 'offer' ) );
}

$mode = $_GET['probe'] ?? '';
if ( 'plain' === $mode || 'unbuffered' === $mode ) {
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	if ( 'plain' === $mode ) {
		ob_start();
	}
} elseif ( 'opaque' === $mode ) {
	ob_start( static fn( string $body ): string => $body );
} elseif ( 'nested' === $mode ) {
	ob_start();
	ob_start();
} elseif ( 'prior' === $mode ) {
	echo 'prior bytes';
}

add_filter( 'rest_pre_serve_request', static function ( bool $served, $response, \WP_REST_Request $request ) use ( $mode, $storage ): bool {
	if ( 'non200' === $mode ) {
		status_header( 206 );
	} elseif ( 'length' === $mode ) {
		header( 'Content-Length: 1', true );
	} elseif ( 'short' === $mode ) {
		$path = $storage->files( (int) $request['account'] )->published_path();
		file_put_contents( $path, '<short' );
	} elseif ( 'abort' === $mode ) {
		register_shutdown_function( static function (): void {
			file_put_contents( WOODEV_FEED_HTTP_FIXTURE . '/abort-status', (string) connection_status() );
		} );
		usleep( 500_000 );
	}
	return $served;
}, 9, 3 );

wp();
