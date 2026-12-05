<?php
/**
 * Two requests going for one article at once.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Data;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Data\Wpdb_Link_Store;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Sqlite_Wpdb;

/**
 * «Is the article free?» and the write that gives it away are one step per account: a competitor that arrives between the two gets
 * nothing (card #1872). The competitor runs from a hook just before the first request's write; the database double refuses a held
 * lock at once, where MySQL would make the competitor wait.
 *
 * @covers \Woodev\Framework\Marketplace\Data\Article_Lock
 * @covers \Woodev\Framework\Marketplace\Data\Wpdb_Link_Store
 */
final class ArticleReservationRaceTest extends TestCase {
	/**
	 * Database.
	 *
	 * @var Sqlite_Wpdb
	 */
	private $db;

	/**
	 * Store.
	 *
	 * @var Wpdb_Link_Store
	 */
	private $store;

	/**
	 * Boots the stubs, the tables and link 1: account 7, product 101, a created card with article `SKU-1`.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		$this->db = new Sqlite_Wpdb();
		Sqlite_Tables::install( $this->db );
		$this->store = new Wpdb_Link_Store( $this->db, Sqlite_Tables::table( 'links' ), Sqlite_Tables::table( 'link_ids' ) );

		$this->store->insert_if_absent( Link_Record::offer( 7, 101, 0, 'SKU-1', [ 'remote_ids' => [ 'sku' => 777 ] ] ) );
		$this->store->set_state( 1, Link_Record::STATE_CREATED );
	}

	/**
	 * Tears the stubs down.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Every write that gives a second product an article cannot slip under a rename that has checked it and not yet written.
	 *
	 * @dataProvider assignments
	 *
	 * @param \Closure $assign `function ( Wpdb_Link_Store $store ): mixed`, gives `NEW` to product 102.
	 * @return void
	 */
	public function test_nothing_takes_the_article_between_a_rename_check_and_its_write( \Closure $assign ): void {
		$this->idle_row( 102 );
		$refused = $this->compete_before( '/SET pending_offer_id/', $assign );

		$this->assertTrue( $this->store->request_offer_id_rename( 7, 1, 'NEW' ) );

		$this->assertTrue( $refused->value, 'the competitor was kept out' );
		$this->assertNull( $this->store->find_by_offer_id( 7, 'NEW' ), 'only the rename holds the article' );
		$this->assertSame( [], $this->db->locks, 'the lock is released' );
	}

	/**
	 * A rename cannot slip under a write that has checked the article and not yet given it away.
	 *
	 * @dataProvider assignments
	 *
	 * @param \Closure $assign `function ( Wpdb_Link_Store $store ): mixed`, gives `NEW` to product 102.
	 * @param string   $write  Pattern of the statement that gives the article away.
	 * @return void
	 */
	public function test_a_rename_cannot_slip_between_an_assignment_check_and_its_write( \Closure $assign, string $write ): void {
		$this->idle_row( 102 );
		$refused = $this->compete_before(
			$write,
			static function ( Wpdb_Link_Store $store ) {
				return $store->request_offer_id_rename( 7, 1, 'NEW' );
			}
		);

		$assign( $this->store );

		$this->assertTrue( $refused->value, 'the rename was kept out' );
		$this->assertNull( $this->store->get( 1 )->pending_offer_id() );
		$this->assertNotNull( $this->store->find_by_offer_id( 7, 'NEW' ) );
		$this->assertSame( [], $this->db->locks, 'the lock is released' );
	}

	/**
	 * Every statement that gives an article to a product.
	 *
	 * @return array<string,array{0:\Closure,1:string}>
	 */
	public static function assignments(): array {
		return [
			'insert_if_absent' => [
				static function ( Wpdb_Link_Store $store ) {
					return $store->insert_if_absent( Link_Record::offer( 7, 103, 0, 'NEW' ) );
				},
				'/^INSERT IGNORE/',
			],
			'insert_card'      => [
				static function ( Wpdb_Link_Store $store ) {
					return $store->insert_card( Link_Record::offer( 7, 103, 0, 'NEW', [ 'remote_ids' => [ 'sku' => 888 ] ] ) );
				},
				'/^INSERT IGNORE/',
			],
			'adopt_card'       => [
				static function ( Wpdb_Link_Store $store ) {
					return $store->adopt_card( 2, [ 'offer_id' => 'NEW', 'state' => Link_Record::STATE_CREATED ] );
				},
				'/SET offer_id/',
			],
			'queue'            => [
				static function ( Wpdb_Link_Store $store ) {
					return $store->queue( 2, 'NEW' );
				},
				'/SET card_state/',
			],
		];
	}

	/**
	 * A lock that is not granted stops the write: nothing is recorded, and the holder keeps its lock.
	 *
	 * @return void
	 */
	public function test_a_lock_that_is_not_granted_writes_nothing(): void {
		$this->idle_row( 102 );
		$this->store->queue( 2, 'SKU-2' );
		$held            = array_keys( $this->lock_names_of( 7 ) );
		$this->db->locks = array_fill_keys( $held, true );

		try {
			$this->store->request_offer_id_rename( 7, 1, 'NEW' );
			$this->fail( 'A refused lock must throw.' );
		} catch ( Persistence_Exception $e ) {
			$this->assertNull( $this->store->get( 1 )->pending_offer_id() );
			$this->assertSame( $held, array_keys( $this->db->locks ) );
		}
	}

	/**
	 * A write the database refuses still releases the lock.
	 *
	 * @return void
	 */
	public function test_a_refused_write_releases_the_lock(): void {
		$this->db->fail_query = static function ( string $query ): bool {
			return false !== strpos( $query, 'SET pending_offer_id' );
		};

		try {
			$this->store->request_offer_id_rename( 7, 1, 'NEW' );
			$this->fail( 'The refused write must throw.' );
		} catch ( Persistence_Exception $e ) {
			$this->assertSame( [], $this->db->locks );
		}
	}

	/**
	 * Inserts an offer row without an article; it gets the next link id.
	 *
	 * @param int $product_id Product.
	 * @return void
	 */
	private function idle_row( int $product_id ): void {
		$this->assertTrue( $this->store->insert_if_absent( Link_Record::offer( 7, $product_id, 0, '' ) ) );
		$this->db->query( 'UPDATE "' . Sqlite_Tables::table( 'links' ) . '" SET offer_id = NULL WHERE wc_product_id = ' . $product_id );
	}

	/**
	 * The names of the locks a write of the account takes, read off a write that is made for it.
	 *
	 * @param int $account_id Account.
	 * @return array<string,true>
	 */
	private function lock_names_of( int $account_id ): array {
		$names = [];

		foreach ( $this->db->statements as $statement ) {
			if ( 1 === preg_match( "/GET_LOCK\\('(woodev_article_{$account_id}_[0-9a-f]+)'/", $statement, $found ) ) {
				$names[ $found[1] ] = true;
			}
		}

		return $names;
	}

	/**
	 * Runs a competitor just before the first statement that matches.
	 *
	 * @param string   $pattern Statement to run before.
	 * @param \Closure $compete `function ( Wpdb_Link_Store $store ): mixed`.
	 * @return \stdClass Its `value` turns true when the competitor was refused the lock.
	 */
	private function compete_before( string $pattern, \Closure $compete ): \stdClass {
		$refused        = new \stdClass();
		$refused->value = false;

		$this->db->before_query_pattern = $pattern;
		$this->db->before_query         = function () use ( $compete, $refused ): void {
			try {
				$compete( $this->store );
			} catch ( Persistence_Exception $e ) {
				$refused->value = true;
			}
		};

		return $refused;
	}
}
