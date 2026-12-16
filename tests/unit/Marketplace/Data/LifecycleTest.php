<?php
/**
 * The lifecycle creates the schema at the right moments and tells the merchant when it cannot.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Data;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Woodev\Framework\Marketplace\Data\Lifecycle;
use Woodev\Framework\Marketplace\Data\Schema;
use Woodev\Framework\Marketplace\Data\Schema_Exception;
use Woodev\Framework\Marketplace\Marketplace_Plugin;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace_Adapter;

/**
 * Drives the real `Woodev_Lifecycle` machinery with a mocked plugin and records `dbDelta` calls.
 */
final class LifecycleTest extends TestCase {
	/**
	 * Statements handed to `dbDelta`, one entry per call.
	 *
	 * @var array<int,array<int,string>>
	 */
	private $delta_batches = [];

	/**
	 * The handler under test.
	 *
	 * @var Lifecycle
	 */
	private $lifecycle;

	/**
	 * Whether `dbDelta` really creates the tables; a test sets it to false to play a database user without CREATE.
	 *
	 * @var bool
	 */
	private $creation_works = true;

	/**
	 * Whether `dbDelta` really adds the columns that are missing; a test sets it to false to play a database user without ALTER.
	 *
	 * @var bool
	 */
	private $alteration_works = true;

	/**
	 * The admin notice handler the plugin mock hands out.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $notices;

	/**
	 * The mocked plugin.
	 *
	 * @var \Mockery\MockInterface
	 */
	private $plugin;

	/**
	 * Option store behind the `get_option()` / `update_option()` doubles.
	 *
	 * @var array<string,mixed>
	 */
	private $options = [];

	/**
	 * Runs once inside the next `dbDelta` call: the other request that arrives while the first one installs.
	 *
	 * @var callable|null
	 */
	private $during_delta;

	/**
	 * Transient store behind the `get_transient()` / `set_transient()` doubles.
	 *
	 * @var array<string,mixed>
	 */
	private $transients = [];

	/**
	 * Builds the handler over a mocked plugin and a recording `wpdb`.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		require_once __DIR__ . '/../Support/wpdb-stub.php';

		$GLOBALS['wpdb'] = $this->database_double(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test database double.

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'dbDelta' )->alias(
			function ( $statements ) {
				$this->delta_batches[] = $statements;

				if ( null !== $this->during_delta ) {
					$hook               = $this->during_delta;
					$this->during_delta = null;
					$hook();
				}

				if ( $this->alteration_works ) {
					$GLOBALS['wpdb']->absent_columns = [];
				}

				if ( $this->creation_works ) {
					foreach ( $statements as $statement ) {
						preg_match( '/^CREATE TABLE (\S+) /', $statement, $matches );
						$GLOBALS['wpdb']->tables[] = $matches[1];
					}
				}

				return [];
			}
		);

		$this->plugin = Mockery::mock( \Woodev_Plugin::class );
		$this->plugin->shouldReceive( 'get_plugin_file' )->andReturn( 'fake-seller/fake-seller.php' );
		$this->plugin->shouldReceive( 'get_id' )->andReturn( 'fake-seller' );
		$this->plugin->shouldReceive( 'get_plugin_name' )->andReturn( 'Fake Seller' );
		$this->plugin->shouldReceive( 'get_plugin_version_name' )->andReturn( 'woodev_fake-seller_version' );
		$this->plugin->shouldReceive( 'get_version' )->andReturn( '2.0.0' );
		$this->plugin->shouldReceive( 'log_debug' );
		$this->plugin->shouldReceive( 'log' )->byDefault();
		$this->notices = Mockery::mock( \Woodev_Admin_Notice_Handler::class );
		$this->plugin->shouldReceive( 'get_admin_notice_handler' )->andReturn( $this->notices );

		$this->lifecycle = new Lifecycle( $this->plugin, new Schema( 'fake' ) );
	}

	/**
	 * Restores the globals and Brain Monkey.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A first install creates every table of the marketplace.
	 *
	 * @return void
	 */
	public function test_install_creates_every_table(): void {
		$this->call( 'install' );

		$this->assertCount( 1, $this->delta_batches );
		$this->assertSame( array_values( ( new Schema( 'fake' ) )->statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' ) ), $this->delta_batches[0] );
		$this->assertCount( 21, $this->delta_batches[0] );
	}

	/**
	 * Every upgrade brings the tables up to date: a later framework release adds a column by changing a statement, and `dbDelta`
	 * applies only the difference.
	 *
	 * @return void
	 */
	public function test_every_upgrade_synchronises_the_tables(): void {
		$this->call( 'upgrade', '1.1.7' );
		$this->call( 'upgrade', '2.0.5' );

		$this->assertCount( 2, $this->delta_batches );
		$this->assertCount( 21, $this->delta_batches[1] );
	}

	/**
	 * Creating the tables twice sends the same statements both times and nothing destructive: `dbDelta` makes the second run a
	 * no-op, and the lifecycle adds no `DROP`, `TRUNCATE`, `DELETE` or `ALTER` of its own.
	 *
	 * @return void
	 */
	public function test_creating_the_tables_again_resends_identical_non_destructive_statements(): void {
		$this->lifecycle->create_tables();
		$this->lifecycle->create_tables();

		$this->assertCount( 2, $this->delta_batches );
		$this->assertSame( $this->delta_batches[0], $this->delta_batches[1] );
		foreach ( $this->delta_batches[0] as $statement ) {
			$this->assertStringStartsWith( 'CREATE TABLE ', $statement );
			$this->assertDoesNotMatchRegularExpression( '/\b(DROP|TRUNCATE|DELETE|ALTER)\b/i', $statement );
		}
	}

	/**
	 * Creating the tables records their names for the uninstaller of an older copy, also when the database refuses a CREATE.
	 *
	 * @return void
	 */
	public function test_creating_the_tables_records_their_names_for_the_uninstaller(): void {
		$this->use_option_store( [] );
		$this->creation_works = false;

		try {
			$this->lifecycle->create_tables();
			$this->fail( 'a refused CREATE is reported' );
		} catch ( Schema_Exception $exception ) {
			$this->assertSame( ( new Schema( 'fake' ) )->table_keys(), $this->options['woodev_fake-seller_schema_tables'] );
		}
	}

	/**
	 * On an up-to-date site `init()` leaves the schema alone.
	 *
	 * @return void
	 */
	public function test_init_on_an_up_to_date_site_does_nothing(): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $name ) {
				return 'woodev_fake-seller_is_active' === $name ? 'yes' : '2.0.0';
			}
		);

		$this->lifecycle->init();

		$this->assertSame( [], $this->delta_batches );
	}

	/**
	 * A request that is not an admin page load (REST, WP-CLI, cron) installs the tables on an early `init` when no version is
	 * stored, and a second such request does nothing (#1727).
	 *
	 * @return void
	 */
	public function test_a_request_outside_admin_installs_once_when_no_version_is_stored(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );
		$this->use_transient_store();
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Actions\expectDone( 'woodev_fake-seller_installed' )->once();

		$this->assertSame( 1, has_action( 'init', [ $this->lifecycle, 'install_outside_admin' ] ), 'hooked early on init' );

		$this->lifecycle->install_outside_admin();
		$this->lifecycle->install_outside_admin();

		$this->assertCount( 1, $this->delta_batches, 'the tables are created once' );
		$this->assertSame( '2.0.0', $this->options['woodev_fake-seller_version'] );
		$this->assertSame( [], $this->transients, 'a successful install leaves no retry mark' );
	}

	/**
	 * With a stored version the early hook is one option read: nothing is created and nothing is marked.
	 *
	 * @return void
	 */
	public function test_a_request_outside_admin_does_nothing_once_a_version_is_stored(): void {
		$this->use_option_store(
			[
				'woodev_fake-seller_is_active' => 'yes',
				'woodev_fake-seller_version'   => '1.1.7',
			]
		);
		$this->use_transient_store();
		Functions\when( 'wp_doing_ajax' )->justReturn( false );

		$this->lifecycle->install_outside_admin();

		$this->assertSame( [], $this->delta_batches );
		$this->assertSame( '1.1.7', $this->options['woodev_fake-seller_version'], 'an upgrade stays the admin lifecycle\'s job' );
		$this->assertSame( [], $this->transients );
	}

	/**
	 * A site whose tables predate a framework release (no schema revision stored) is brought up to date by the first request of any
	 * kind — here a cron / REST one, with the consuming plugin's version unchanged — before anything reads the new column: `dbDelta`
	 * runs once with every table, the revision is stored, and the next request is one option read (#1797).
	 *
	 * @return void
	 */
	public function test_a_cron_request_brings_an_installed_site_up_to_the_framework_schema_without_a_plugin_upgrade(): void {
		$this->use_option_store(
			[
				'woodev_fake-seller_is_active' => 'yes',
				'woodev_fake-seller_version'   => '2.0.0',
			]
		);
		$this->use_transient_store();
		Functions\when( 'wp_doing_ajax' )->justReturn( false );

		$this->assertSame( 2, has_action( 'init', [ $this->lifecycle, 'bring_schema_up_to_date' ] ), 'hooked on init, after the early install' );

		$this->lifecycle->init(); // The plugin's own lifecycle: version equal, nothing to do.
		$this->assertSame( [], $this->delta_batches );

		$this->lifecycle->bring_schema_up_to_date();
		$this->lifecycle->bring_schema_up_to_date();

		$this->assertCount( 1, $this->delta_batches, 'the tables are synchronised once' );
		$this->assertSame( array_values( ( new Schema( 'fake' ) )->statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' ) ), $this->delta_batches[0] );
		$this->assertSame( Schema::REVISION, $this->options['woodev_fake-seller_schema_revision'] );
		$this->assertSame( '2.0.0', $this->options['woodev_fake-seller_version'], 'the plugin version is not touched' );
		$this->assertSame( [], $this->transients );
	}

	/**
	 * A site that stored an earlier revision (the interim one that only added the cards table included) is brought to the current one: the article
	 * change columns of `links` come with `dbDelta`, and the revision moves on.
	 *
	 * @return void
	 */
	public function test_a_site_at_an_earlier_revision_is_brought_up_to_the_current_one(): void {
		$this->use_transient_store();

		foreach ( [ 0, 1, 2, 3 ] as $stored ) {
			$this->delta_batches = [];
			$this->use_option_store(
				[
					'woodev_fake-seller_version'         => '2.0.0',
					'woodev_fake-seller_schema_revision' => $stored,
				]
			);

			$this->lifecycle->bring_schema_up_to_date();

			$this->assertCount( 1, $this->delta_batches, "revision {$stored} is synchronised" );
			$this->assertSame( Schema::REVISION, $this->options['woodev_fake-seller_schema_revision'] );
			$this->assertStringContainsString( 'rename_confirmed', implode( "\n", $this->delta_batches[0] ) );
			$this->assertStringContainsString( 'processing_since', implode( "\n", $this->delta_batches[0] ), 'The posting\'s processing date (#1933) comes with it.' );
		}
	}

	/**
	 * A site already at the framework's revision, a site that is not installed yet, and a held lock cost nothing.
	 *
	 * @return void
	 */
	public function test_the_schema_gate_does_nothing_when_current_not_installed_or_locked(): void {
		$this->use_transient_store();

		$this->use_option_store(
			[
				'woodev_fake-seller_version'               => '2.0.0',
				'woodev_fake-seller_schema_revision'       => Schema::REVISION,
				'woodev_fake-seller_feed_schema_installed' => 1,
			]
		);
		$this->lifecycle->bring_schema_up_to_date();

		$this->use_option_store( [] );
		$this->lifecycle->bring_schema_up_to_date();

		$this->use_option_store( [ 'woodev_fake-seller_version' => '2.0.0' ] );
		$GLOBALS['wpdb']->locks['woodev_fake-seller_install_lock'] = time() . '|someone-else';
		$this->lifecycle->bring_schema_up_to_date();

		$this->assertSame( [], $this->delta_batches );
		$this->assertArrayNotHasKey( 'woodev_fake-seller_schema_revision', $this->options );
	}

	public function test_a_later_file_opt_in_adds_the_table_on_an_already_current_site(): void {
		$this->use_option_store(
			[
				'woodev_fake-seller_version'         => '2.0.0',
				'woodev_fake-seller_schema_revision' => Schema::REVISION,
			]
		);
		$this->use_transient_store();
		$schema  = new Schema( 'fake', true );
		$handler = new Lifecycle( $this->plugin, $schema );
		$handler->bring_schema_up_to_date();
		$handler->bring_schema_up_to_date();

		$this->assertCount( 1, $this->delta_batches );
		$this->assertContains( $schema->table_name( 'feed_items', 'wp_' ), $GLOBALS['wpdb']->tables );
		$this->assertSame( Schema::FEED_REVISION, $this->options['woodev_fake-seller_feed_schema_installed'] );
	}

	/**
	 * A database user that cannot create or alter tables stores no revision, tells the merchant, and is not retried by every request.
	 *
	 * @return void
	 */
	public function test_a_failed_schema_synchronisation_stores_no_revision_and_is_not_retried_at_once(): void {
		$this->use_option_store( [ 'woodev_fake-seller_version' => '2.0.0' ] );
		$this->use_transient_store();
		$this->creation_works = false;
		$this->expect_failure_notice();

		$this->lifecycle->bring_schema_up_to_date();
		$this->lifecycle->bring_schema_up_to_date();

		$this->assertCount( 1, $this->delta_batches, 'the second request waits for the retry mark to lapse' );
		$this->assertArrayNotHasKey( 'woodev_fake-seller_schema_revision', $this->options );
		$this->assertArrayHasKey( 'woodev_fake-seller_schema_retry', $this->transients );
	}

	/**
	 * A refused `ALTER TABLE … ADD COLUMN` leaves every table in place, so `dbDelta` returns normally and the table names prove nothing:
	 * the gate stores no revision, tells the merchant and sets the retry mark, and once the `ALTER` is allowed the retry adds the column
	 * and stores the revision (#1829).
	 *
	 * @return void
	 */
	public function test_a_refused_column_change_stores_no_revision_and_the_retry_adds_it(): void {
		$this->use_option_store( [ 'woodev_fake-seller_version' => '2.0.0' ] );
		$this->use_transient_store();
		$this->expect_failure_notice();

		$sync_state                      = ( new Schema( 'fake' ) )->table_name( 'sync_state', 'wp_' );
		$GLOBALS['wpdb']->tables         = ( new Schema( 'fake' ) )->table_names( 'wp_' );
		$GLOBALS['wpdb']->absent_columns = [ $sync_state . '.pending_source' ];
		$this->alteration_works          = false;

		$this->lifecycle->bring_schema_up_to_date();
		$this->lifecycle->bring_schema_up_to_date();

		$this->assertCount( 1, $this->delta_batches, 'the second request waits for the retry mark to lapse' );
		$this->assertArrayNotHasKey( 'woodev_fake-seller_schema_revision', $this->options, 'no revision is saved while a column is missing' );
		$this->assertArrayHasKey( 'woodev_fake-seller_schema_retry', $this->transients, 'the retry mark is set' );
		$this->assertSame( [], $GLOBALS['wpdb']->locks, 'the lock is released' );

		// The next window: the database user may alter again.
		$this->transients       = [];
		$this->alteration_works = true;

		$this->lifecycle->bring_schema_up_to_date();

		$this->assertCount( 2, $this->delta_batches, 'the retry runs dbDelta again' );
		$this->assertSame( [], $GLOBALS['wpdb']->absent_columns, 'the column landed' );
		$this->assertSame( Schema::REVISION, $this->options['woodev_fake-seller_schema_revision'] );
		$this->assertSame( [], $this->transients );
	}

	/**
	 * A fresh install and an upgrade store the revision too, so the gate does not run `dbDelta` a second time on the next request.
	 *
	 * @return void
	 */
	public function test_an_install_and_an_upgrade_store_the_schema_revision(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );

		$this->call( 'install' );

		$this->assertSame( Schema::REVISION, $this->options['woodev_fake-seller_schema_revision'] );

		unset( $this->options['woodev_fake-seller_schema_revision'] );
		$this->call( 'upgrade', '1.1.7' );

		$this->assertSame( Schema::REVISION, $this->options['woodev_fake-seller_schema_revision'] );
	}

	/**
	 * An admin page load is the parent's: the early hook leaves it alone, so the install does not run twice there.
	 *
	 * @return void
	 */
	public function test_an_admin_page_load_is_left_to_the_parent_hook(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );
		$this->use_transient_store();
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );

		$this->lifecycle->install_outside_admin();

		$this->assertSame( [], $this->delta_batches );
		$this->assertArrayNotHasKey( 'woodev_fake-seller_version', $this->options );
	}

	/**
	 * A second request that reaches the first install while the first one is inside `dbDelta` does not install: the tables are
	 * created once and the `…_installed` callbacks run once, whichever entry point (admin `init()` or the early hook) each took.
	 *
	 * @return void
	 */
	public function test_a_second_entry_during_the_first_install_does_not_install_again(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );
		$this->use_transient_store();
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Actions\expectDone( 'woodev_fake-seller_installed' )->once();

		$this->during_delta = function (): void {
			$this->lifecycle->init(); // The admin entry point of a second request.
			$this->lifecycle->install_outside_admin(); // And its non-admin one.
		};

		$this->lifecycle->install_outside_admin();

		$this->assertCount( 1, $this->delta_batches, 'one dbDelta run' );
		$this->assertSame( '2.0.0', $this->options['woodev_fake-seller_version'] );
		$this->assertSame( [], $GLOBALS['wpdb']->locks, 'the lock is released' );
		$this->assertSame( [], $this->transients, 'losing the lock is not a failed install' );
	}

	/**
	 * A lock row that is held and fresh keeps a request from installing; one left by a crashed request is taken over.
	 *
	 * @return void
	 */
	public function test_a_held_lock_blocks_the_install_until_it_is_stale(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );

		$GLOBALS['wpdb']->locks['woodev_fake-seller_install_lock'] = time() . '|other-request';
		$this->lifecycle->init();

		$this->assertSame( [], $this->delta_batches, 'held: skipped' );
		$this->assertArrayNotHasKey( 'woodev_fake-seller_version', $this->options );

		$GLOBALS['wpdb']->locks['woodev_fake-seller_install_lock'] = ( time() - 3600 ) . '|crashed-request';
		$this->lifecycle->init();

		$this->assertCount( 1, $this->delta_batches, 'stale: taken over' );
		$this->assertSame( '2.0.0', $this->options['woodev_fake-seller_version'] );
		$this->assertSame( [], $GLOBALS['wpdb']->locks );
	}

	/**
	 * A request that finds the version stored once it holds the lock installs nothing.
	 *
	 * @return void
	 */
	public function test_the_version_is_read_again_under_the_lock(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );

		$reads = 0;
		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) use ( &$reads ) {
				if ( 'woodev_fake-seller_version' === $name && 2 === ++$reads ) {
					return '2.0.0'; // The winner of the previous round stored it after our first look.
				}

				return $this->options[ $name ] ?? $fallback;
			}
		);

		$this->lifecycle->init();

		$this->assertSame( [], $this->delta_batches );
		$this->assertSame( [], $GLOBALS['wpdb']->locks, 'the lock is released' );
	}

	/**
	 * A refused CREATE stores no version, so the early hook would try again on every request: it marks the failure and waits.
	 *
	 * @return void
	 */
	public function test_a_failed_install_outside_admin_is_not_retried_on_every_request(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );
		$this->use_transient_store();
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		$this->creation_works = false;
		$this->expect_failure_notice();

		$this->lifecycle->install_outside_admin();
		$this->lifecycle->install_outside_admin();

		$this->assertCount( 1, $this->delta_batches, 'the second request waits for the mark to expire' );
		$this->assertArrayNotHasKey( 'woodev_fake-seller_version', $this->options );
		$this->assertArrayHasKey( 'woodev_fake-seller_schema_retry', $this->transients );
	}

	/**
	 * Deactivation keeps the data: the handler overrides neither `deactivate()` nor the deactivation handler.
	 *
	 * @return void
	 */
	public function test_deactivation_removes_nothing(): void {
		foreach ( [ 'deactivate', 'handle_deactivation' ] as $method ) {
			$declaring = ( new ReflectionMethod( Lifecycle::class, $method ) )->getDeclaringClass()->getName();

			$this->assertSame( \Woodev_Lifecycle::class, $declaring, "{$method} is the framework's" );
		}
	}

	/**
	 * `dbDelta` returns normally when every CREATE is refused, so the lifecycle looks the tables up and throws, naming what is
	 * missing.
	 *
	 * @return void
	 */
	public function test_create_tables_throws_when_a_table_is_missing_afterwards(): void {
		$this->creation_works = false;

		try {
			$this->lifecycle->create_tables();
			$this->fail( 'A missing table must raise Schema_Exception.' );
		} catch ( Schema_Exception $exception ) {
			$this->assertStringContainsString( 'wp_woodev_fake_accounts', $exception->getMessage() );
			$this->assertStringContainsString( 'wp_woodev_fake_catalog_cache', $exception->getMessage() );
		}
	}

	/**
	 * The lookup asks for the marketplace's own prefix, so another marketplace's tables never make this one look complete.
	 *
	 * @return void
	 */
	public function test_another_marketplaces_tables_do_not_count(): void {
		$GLOBALS['wpdb']->tables = ( new Schema( 'other' ) )->table_names( 'wp_' );
		$this->creation_works    = false;

		$this->expectException( Schema_Exception::class );

		$this->lifecycle->create_tables();
	}

	/**
	 * Table names come back in the case the server stores them: a capitalised site prefix must not look like missing tables.
	 *
	 * @return void
	 */
	public function test_table_lookup_ignores_case(): void {
		$GLOBALS['wpdb']->prefix = 'WP_';
		$GLOBALS['wpdb']->tables = array_map( 'strtolower', ( new Schema( 'fake' ) )->table_names( 'WP_' ) );
		$this->creation_works    = false;

		$this->lifecycle->create_tables();

		$this->assertCount( 1, $this->delta_batches );
	}

	/**
	 * Install path: a refused CREATE leaves no stored version and fires no `_installed` action, tells the merchant, and the next
	 * page load installs once the database allows it.
	 *
	 * @return void
	 */
	public function test_failed_install_stores_no_version_and_a_retry_installs(): void {
		$this->use_option_store( [ 'woodev_fake-seller_is_active' => 'yes' ] );
		$this->creation_works = false;
		$this->expect_failure_notice();
		Actions\expectDone( 'woodev_fake-seller_installed' )->once();

		$this->lifecycle->init();

		$this->assertArrayNotHasKey( 'woodev_fake-seller_version', $this->options, 'the failed install must not count as installed' );

		$this->creation_works = true;
		$this->lifecycle->init();

		$this->assertSame( '2.0.0', $this->options['woodev_fake-seller_version'] );
		$this->assertCount( 2, $this->delta_batches, 'one failed run, one that created the tables' );
	}

	/**
	 * Upgrade path: a shop on an older version stays on it while CREATE is refused, and upgrades on the retry.
	 *
	 * @return void
	 */
	public function test_failed_upgrade_keeps_the_old_version_and_a_retry_upgrades(): void {
		$this->use_option_store(
			[
				'woodev_fake-seller_is_active' => 'yes',
				'woodev_fake-seller_version'   => '1.1.7',
			]
		);
		$this->creation_works = false;
		$this->expect_failure_notice();
		Actions\expectDone( 'woodev_fake-seller_updated' )->once()->with( '1.1.7' );

		$this->lifecycle->init();

		$this->assertSame( '1.1.7', $this->options['woodev_fake-seller_version'] );

		$this->creation_works = true;
		$this->lifecycle->init();

		$this->assertSame( '2.0.0', $this->options['woodev_fake-seller_version'] );
	}

	/**
	 * Without a given schema the handler takes the id of the plugin's adapter, so the base class can install it with no argument.
	 *
	 * @return void
	 */
	public function test_the_schema_comes_from_the_adapter_of_a_marketplace_plugin(): void {
		$plugin = Mockery::mock( Marketplace_Plugin::class );
		$plugin->shouldReceive( 'get_plugin_file' )->andReturn( 'fake-seller/fake-seller.php' );
		$plugin->shouldReceive( 'get_id' )->andReturn( 'fake-seller' );
		$plugin->shouldReceive( 'get_marketplace_adapter' )->andReturn( new Fake_Marketplace_Adapter() );

		$lifecycle = new Lifecycle( $plugin );
		$lifecycle->create_tables();

		$this->assertSame( array_values( ( new Schema( ( new Fake_Marketplace_Adapter() )->id() ) )->statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' ) ), $this->delta_batches[0] );
	}

	/**
	 * A plugin that is not a marketplace plugin must say which schema it wants.
	 *
	 * @return void
	 */
	public function test_a_plain_plugin_needs_a_schema(): void {
		$lifecycle = new Lifecycle( $this->plugin );

		$this->expectException( \LogicException::class );

		$lifecycle->create_tables();
	}

	/**
	 * A `wpdb` that lists the tables it was told exist and ignores the rest.
	 *
	 * @return object
	 */
	private function database_double(): object {
		return new class() extends \wpdb {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * Options table name.
			 *
			 * @var string
			 */
			public $options = 'wp_options';

			/**
			 * Tables that exist, as the database would list them.
			 *
			 * @var string[]
			 */
			public $tables = [];

			/**
			 * Lock rows of the `options` table, by option name.
			 *
			 * @var array<string,string>
			 */
			public $locks = [];

			/**
			 * Columns the database does not have, as `full table name.column`.
			 *
			 * @var string[]
			 */
			public $absent_columns = [];

			/**
			 * Charset clause.
			 *
			 * @return string
			 */
			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4';
			}

			/**
			 * Fills `%s` with the quoted value.
			 *
			 * @param string $query SQL.
			 * @param string ...$args Values.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				foreach ( $args as $arg ) {
					$query = (string) preg_replace( '/%s/', "'" . str_replace( '\\', '\\\\', (string) $arg ) . "'", $query, 1 );
				}

				return $query;
			}

			/**
			 * Returns the text unchanged.
			 *
			 * @param string $text Text.
			 * @return string
			 */
			public function esc_like( string $text ): string {
				return $text;
			}

			/**
			 * Answers `SHOW TABLES LIKE` with the existing tables that start with the asked prefix.
			 *
			 * @param string $query SQL with the pattern filled in.
			 * @return string[]
			 */
			public function get_col( string $query = '' ): array {
				preg_match( "/LIKE '(.*)%'/", $query, $matches );
				$prefix = strtolower( $matches[1] ?? '' );

				return array_values(
					array_filter(
						$this->tables,
						static function ( string $table ) use ( $prefix ): bool {
							return 0 === strpos( strtolower( $table ), $prefix );
						}
					)
				);
			}

			/**
			 * The live accounts index after a successful dbDelta.
			 *
			 * @param string $query  Prepared index lookup.
			 * @param string $format Row format.
			 * @return array<int,array<string,mixed>>
			 */
			public function get_results( string $query, string $format ): array {
				if ( false !== strpos( $query, 'account_listing' ) ) {
					return [
						[ 'Key_name' => 'account_listing', 'Seq_in_index' => 1, 'Column_name' => 'account_id', 'Sub_part' => null ],
						[ 'Key_name' => 'account_listing', 'Seq_in_index' => 2, 'Column_name' => 'listing_id', 'Sub_part' => null ],
						[ 'Key_name' => 'feed_link', 'Seq_in_index' => 1, 'Column_name' => 'link_id', 'Sub_part' => null ],
						[ 'Key_name' => 'asset_revision', 'Seq_in_index' => 1, 'Column_name' => 'account_id', 'Sub_part' => null ],
						[ 'Key_name' => 'asset_revision', 'Seq_in_index' => 2, 'Column_name' => 'asset_revision', 'Sub_part' => null ],
					];
				}
				return [
					[ 'Seq_in_index' => 1, 'Column_name' => 'seller_id', 'Sub_part' => null ],
					[ 'Seq_in_index' => 2, 'Column_name' => 'seller_confirmed', 'Sub_part' => null ],
				];
			}

			/**
			 * Looks up a column or first-install lock.
			 */
			public function get_var( string $query = '' ) {
				if ( preg_match( '/^SHOW COLUMNS FROM `([^`]+)` LIKE \'([^\']+)\'$/', $query, $matches ) ) {
					$exists = in_array( strtolower( $matches[1] ), array_map( 'strtolower', $this->tables ), true ) && ! in_array( $matches[1] . '.' . $matches[2], $this->absent_columns, true );

					return $exists ? $matches[2] : null;
				}

				if ( preg_match( "/SELECT option_value FROM \S+ WHERE option_name = '([^']+)'/", $query, $matches ) && isset( $this->locks[ $matches[1] ] ) ) {
					return $this->locks[ $matches[1] ];
				}

				return null;
			}

			/**
			 * Plays the first-install lock rows: `INSERT IGNORE` (one winner), the compare-and-set `UPDATE` and the owner's `DELETE`.
			 *
			 * @param string $query SQL with the values filled in.
			 * @return int Rows affected.
			 */
			public function query( string $query ): int {
				if ( preg_match( "/^INSERT IGNORE INTO \S+ .* VALUES \( '([^']+)', '([^']+)'/", $query, $matches ) ) {
					if ( isset( $this->locks[ $matches[1] ] ) ) {
						return 0;
					}

					$this->locks[ $matches[1] ] = $matches[2];

					return 1;
				}

				if ( preg_match( "/^UPDATE \S+ SET option_value = '([^']+)' WHERE option_name = '([^']+)' AND option_value = '([^']+)'/", $query, $matches ) ) {
					if ( ( $this->locks[ $matches[2] ] ?? null ) !== $matches[3] ) {
						return 0;
					}

					$this->locks[ $matches[2] ] = $matches[1];

					return 1;
				}

				if ( preg_match( "/^DELETE FROM \S+ WHERE option_name = '([^']+)' AND option_value = '([^']+)'/", $query, $matches ) && ( $this->locks[ $matches[1] ] ?? null ) === $matches[2] ) {
					unset( $this->locks[ $matches[1] ] );

					return 1;
				}

				return 0;
			}

			/**
			 * Event history write of the framework.
			 *
			 * @return int
			 */
			public function replace(): int {
				return 1;
			}
		};
	}

	/**
	 * Backs `get_option()` / `update_option()` with an array and stubs the helpers the framework's `init()` uses.
	 *
	 * @param array<string,mixed> $initial Options present at the start.
	 * @return void
	 */
	private function use_option_store( array $initial ): void {
		$this->options = $initial;

		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) {
				return $this->options[ $name ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'current_time' )->justReturn( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	/**
	 * Backs `get_transient()` / `set_transient()` with {@see self::$transients}.
	 *
	 * @return void
	 */
	private function use_transient_store(): void {
		$this->transients = [];

		Functions\when( 'get_transient' )->alias(
			function ( string $name ) {
				return $this->transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $name, $value ): bool {
				$this->transients[ $name ] = $value;

				return true;
			}
		);
	}

	/**
	 * Expects the failure to be logged and shown once, as an error notice that cannot be dismissed.
	 *
	 * @return void
	 */
	private function expect_failure_notice(): void {
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		$this->plugin->shouldReceive( 'log' )->once()->with( Mockery::pattern( '/^Schema creation failed/' ) );
		$this->notices->shouldReceive( 'add_admin_notice' )
			->once()
			->with(
				Mockery::type( 'string' ),
				'woodev_fake-seller_schema_failed',
				Mockery::on(
					static function ( array $params ): bool {
						return 'notice-error' === $params['notice_class'] && false === $params['dismissible'];
					}
				)
			);
	}

	/**
	 * Calls a protected lifecycle method.
	 *
	 * @param string $method  Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call( string $method, ...$args ) {
		$reflection = new ReflectionMethod( $this->lifecycle, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}

		return $reflection->invoke( $this->lifecycle, ...$args );
	}
}
