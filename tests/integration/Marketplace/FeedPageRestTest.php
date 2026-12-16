<?php
/**
 * Local feed page routes against real WordPress REST, account stores and AF2e storage.
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Uninstaller;
use Woodev\Framework\Marketplace\Feed\Feed_Storage;
use Woodev\Tests\Integration\TestCase;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;

require_once dirname( __DIR__, 2 ) . '/e2e/fixtures/af3-local-feed.php';

final class FeedPageRestTest extends TestCase {

	private const ROUTE = '/woodev/v1/admin/marketplace/af3-ci/feed';

	public function test_local_routes_advertise_and_enforce_the_write_gate_without_read_side_effects(): void {
		global $wpdb;

		// Register both IDs before their constructors resolve the loader metadata.
		// The test constructs each adapter itself and wires only the private admin routes.
		foreach ( [ 'af3-ci' => 9091, 'af3-ci-other' => 9092 ] as $id => $download_id ) {
			$this->assertTrue(
				\Woodev_Plugin_Bootstrap::instance()->register_loader_definition( [
					'plugin_id'         => $id,
					'download_id'       => $download_id,
					'plugin_name'       => $id,
					'plugin_version'    => '1.0.0',
					'framework_version' => '2.0.2',
					'plugin_file'       => __FILE__,
					'platform'          => 'wordpress',
					'requirements'      => [ 'php' => '7.4', 'wordpress' => '6.3', 'woocommerce' => '7.0' ],
					'callback'          => static function (): void {},
				] )
			);
		}

		$adapter = new \AF3_Fixture_Adapter( null, [ 'id' => 'af3ci' ] );
		$plugin = new \AF3_Fixture_Plugin( 'af3-ci', $adapter );
		$other = new \AF3_Fixture_Plugin( 'af3-ci-other', new Fake_Marketplace_Adapter( null, [ 'id' => 'af3ciother' ] ) );
		$this->assertSame( 9091, $plugin->get_download_id() );
		$this->assertSame( 9092, $other->get_download_id() );
		$storage = new Feed_Storage( $wpdb, Uninstaller::option_prefix( 'af3-ci' ) );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		// The fixture schema is transactional under the WordPress temporary-table filters.
		$previous_server = $GLOBALS['wp_rest_server'] ?? null;
		$no_remote = static function () {
			throw new \LogicException( 'The fixture must never call HTTP.' );
		};
		add_filter( 'pre_http_request', $no_remote );

		try {
			// These fixtures were constructed after the base TestCase seeded its claims.
			$this->seed_in_force_license_claims();
			$plugin->seed( $other );
			$plugin->register_marketplace_flows();
			$other->register_marketplace_flows();
			$GLOBALS['wp_rest_server'] = null;
			wp_set_current_user( $admin );
			$server = rest_get_server();
			$this->assertArrayHasKey( self::ROUTE, $server->get_routes() );
			$this->assertArrayNotHasKey( '/woodev/v1/admin/marketplace/af3-ci-other/feed', $server->get_routes() );

			wp_set_current_user( $reader );
			$this->assertSame( 403, $this->request( $server )->get_status() );
			$this->assertSame( 403, $this->request( $server, '101', 'load-now', 'load-fixture-101' )->get_status() );
			wp_set_current_user( $admin );

			$plugin->allow_writes = false;
			$files = $storage->inspect_files( 101 );
			$this->assertNotNull( $files );
			$before = $files->read( 'build.json' );
			$queries = static function ( string $sql ): string {
				if ( ! preg_match( '/^\s*SELECT\b/i', $sql ) ) {
					throw new \LogicException( 'Feed GET must not write database state or schedule work: ' . $sql );
				}
				return $sql;
			};
			$no_jobs = static function () {
				throw new \LogicException( 'Feed GET must not schedule work.' );
			};
			$job_hooks = [ 'pre_schedule_event', 'pre_as_enqueue_async_action', 'pre_as_schedule_single_action' ];
			foreach ( $job_hooks as $hook ) {
				add_filter( $hook, $no_jobs );
			}
			add_filter( 'query', $queries );
			try {
				$response = $this->request( $server );
				$state = $response->get_data();
				$unbuilt = $this->request( $server, '104' )->get_data();
				$this->assertSame( 404, $this->request( $server, '103' )->get_status() );
			} finally {
				remove_filter( 'query', $queries );
				foreach ( $job_hooks as $hook ) {
					remove_filter( $hook, $no_jobs );
				}
			}
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
			$this->assertEqualsCanonicalizing( [ '101', '102', '104' ], array_column( $state['accounts'], 'value' ) );
			$this->assertSame( [ 'profile', 'schedule', 'last_load', 'reconciliation' ], array_keys( $state['local'] ) );
			$this->assertArrayNotHasKey( 'canAct', $state );
			$this->assertTrue( $state['canRelease'] );
			$this->assertTrue( $state['releaseDisabled'] );
			$this->assertFalse( $state['file']['frozen'] );
			$this->assertSame( $before['hold'], $state['file']['hold'] );
			$this->assertNull( $state['loadNow'] );
			$this->assertSame( '', $unbuilt['file']['url'] );
			$this->assertNull( $storage->token( 104 ) );
			$this->assertNull( $storage->inspect_files( 104 ) );
			$this->assertSame( $before, $files->read( 'build.json' ) );
			$this->assertSame( 100, $files->published_active_count() );

			$candidate = $state['file']['hold']['candidate_id'];
			$this->assertSame( 403, $this->request( $server, '101', 'release', $candidate )->get_status() );
			$this->assertSame( 403, $this->request( $server, '101', 'load-now', 'load-fixture-101' )->get_status() );
			$plugin->allow_writes = true;
			$this->assertFalse( $this->request( $server )->get_data()['releaseDisabled'] );
			$this->assertSame( 400, $this->request( $server, '101', 'release', $candidate, false )->get_status() );
			$this->assertSame( 404, $this->request( $server, '103', 'release', $candidate )->get_status() );
			$this->assertSame( 409, $this->request( $server, '104', 'release', $candidate )->get_status() );
			$this->assertSame( 409, $this->request( $server, '101', 'release', 'stale-revision' )->get_status() );
			$this->assertSame( 204, $this->request( $server, '101', 'release', $candidate )->get_status() );
			$this->assertSame( 409, $this->request( $server, '101', 'release', $candidate )->get_status() );
			$this->assertSame( 10, $files->published_active_count() );
			$this->assertNull( $this->request( $server )->get_data()['file']['hold'] );
			$this->assertSame( 204, $this->request( $server, '101', 'load-now', 'load-fixture-101' )->get_status() );
			$this->assertSame( 409, $this->request( $server, '101', 'load-now', 'load-fixture-101' )->get_status() );
			$this->assertSame( $state['local'], $this->request( $server )->get_data()['local'] );
		} finally {
			remove_filter( 'pre_http_request', $no_remote );
			$storage->remove_all();
			$GLOBALS['wp_rest_server'] = $previous_server;
			wp_set_current_user( 0 );
		}
	}

	private function request( \WP_REST_Server $server, string $account = '101', string $action = '', string $revision = '', bool $confirmed = true ): \WP_REST_Response {
		if ( '' === $action ) {
			$request = new \WP_REST_Request( 'GET', self::ROUTE );
			$request->set_query_params( [ 'account' => $account ] );
		} else {
			$request = new \WP_REST_Request( 'POST', self::ROUTE . '/actions/' . $action );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( [ 'account' => $account, 'revision' => $revision, 'confirmed' => $confirmed ] ) );
		}
		return $server->dispatch( $request );
	}
}
