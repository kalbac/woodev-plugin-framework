<?php
/**
 * Unit tests for the batch the registry order writer writes in one claim.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Orders;

use Woodev\Framework\Marketplace\Orders\Group_Order_Writer;
use Woodev\Framework\Marketplace\Orders\Order_DTO;
use Woodev\Framework\Marketplace\Orders\Order_Line;
use Woodev\Framework\Marketplace\Orders\Order_Registry;
use Woodev\Framework\Marketplace\Orders\Order_Store;
use Woodev\Framework\Marketplace\Orders\Registry_Order_Writer;
use Woodev\Framework\Marketplace\Orders\Seller_Delivery;
use Woodev\Framework\Marketplace\Orders\Status_Map;
use Woodev\Framework\Marketplace\Price\Money;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Sqlite_Wpdb;
use Woodev\Tests\Unit\TestCase;

/**
 * A whole cart in one call takes its first real status once, with every line of the batch (#2081): the store is asked to update
 * one time, and that one update carries all the lines and the status together — which is what WooCommerce's «New order» e-mail
 * sees. The registry is the real one, on SQLite.
 *
 * @covers \Woodev\Framework\Marketplace\Orders\Registry_Order_Writer
 * @covers \Woodev\Framework\Marketplace\Orders\Order_DTO
 * @covers \Woodev\Framework\Marketplace\Orders\Order_Line
 */
final class RegistryOrderWriterBatchTest extends TestCase {
	/**
	 * @var Sqlite_Wpdb
	 */
	private $db;

	/**
	 * What the store was asked to write, newest last: the DTO, the status and whether it was the first real save.
	 *
	 * @var array<int,array{dto:Order_DTO,status:string,created:bool}>
	 */
	private $written = [];

	protected function setUp(): void {
		parent::setUp();

		$this->db      = new Sqlite_Wpdb();
		$this->written = [];
		Sqlite_Tables::install( $this->db );
	}

	public function test_a_batch_of_new_members_takes_its_status_once_with_every_line(): void {
		$writer = $this->writer();

		$this->assertInstanceOf( Group_Order_Writer::class, $writer );

		$order = $writer->upsert_members(
			[ self::member( '11' ), self::member( '12' ), self::member( '13' ) ],
			new Status_Map()
		);

		$this->assertSame( 700, $order->get_id() );
		$this->assertCount( 1, $this->written, 'one status write for the whole cart, not one per member' );
		$this->assertTrue( $this->written[0]['created'] );
		$this->assertSame( 'processing', $this->written[0]['status'] );
		$this->assertSame( [ '11', '12', '13' ], self::units_of_lines( $this->written[0]['dto'] ) );
		$this->assertSame( [ '11', '12', '13' ], self::ids( $this->written[0]['dto']->units() ) );
	}

	public function test_a_batch_folds_the_stored_members_of_the_cart(): void {
		$writer = $this->writer();

		$writer->upsert_member( self::member( '11' ), new Status_Map() );
		$this->written = [];

		$writer->upsert_members( [ self::member( '12' ), self::member( '13' ) ], new Status_Map() );

		$this->assertCount( 1, $this->written );
		$this->assertFalse( $this->written[0]['created'] );
		$this->assertSame( [ '11', '12', '13' ], self::units_of_lines( $this->written[0]['dto'] ) );
	}

	public function test_a_stale_member_of_a_batch_keeps_the_stored_snapshot(): void {
		$writer = $this->writer();

		$writer->upsert_member( self::member( '11', Status_Map::NEW, '2026-11-03T10:00:00Z', 2 ), new Status_Map() );
		$this->written = [];

		$writer->upsert_members(
			[
				self::member( '11', Status_Map::NEW, '2026-11-02T10:00:00Z', 1 ),
				self::member( '12', Status_Map::NEW, '2026-11-02T10:00:00Z' ),
			],
			new Status_Map()
		);

		$lines = $this->written[0]['dto']->lines();

		$this->assertCount( 2, $lines );
		$this->assertSame( 2, $lines[0]->quantity(), 'the stored snapshot is newer, the batch member is ignored' );
		$this->assertSame( 1, $lines[1]->quantity() );
	}

	public function test_the_delivery_of_the_last_accepted_member_of_a_batch_wins(): void {
		$writer = $this->writer();

		$writer->upsert_members(
			[
				self::delivered( 'u1', '2026-11-02T10:00:00Z', 'first' ),
				self::delivered( 'u2', '2026-11-02T10:00:00Z', 'second' ),
			],
			new Status_Map()
		);

		$this->assertSame( 'second', $this->written[0]['dto']->delivery()->recipient() );
	}

	public function test_a_stale_member_of_a_batch_brings_no_delivery(): void {
		$writer = $this->writer();

		$writer->upsert_member( self::delivered( 'u1', '2026-11-03T10:00:00Z', 'new' ), new Status_Map() );
		$this->written = [];

		$writer->upsert_members(
			[
				self::delivered( 'u1', '2026-11-02T10:00:00Z', 'old' ),
				self::member( 'u2', Status_Map::NEW, '2026-11-02T10:00:00Z' ),
			],
			new Status_Map()
		);

		$this->assertNull( $this->written[0]['dto']->delivery() );
	}

	public function test_a_cancelled_member_of_a_batch_loses_its_line_and_stays_among_the_units(): void {
		$writer = $this->writer();

		$writer->upsert_members(
			[
				self::member( '11' ),
				self::member( '12' ),
				self::member( '11', Status_Map::CANCELLED ),
			],
			new Status_Map()
		);

		$dto = $this->written[0]['dto'];

		$this->assertSame( [ '12' ], self::units_of_lines( $dto ) );
		$this->assertSame( [ '11', '12' ], self::ids( $dto->units() ) );
		$this->assertTrue( $dto->units()[0]->is_cancelled() );
	}

	public function test_an_empty_batch_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );

		$this->writer()->upsert_members( [], new Status_Map() );
	}

	public function test_a_batch_of_two_groups_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );

		$this->writer()->upsert_members(
			[ self::member( '11' ), self::member( '12', Status_Map::NEW, '', 1, 1, 'cart-2' ) ],
			new Status_Map()
		);
	}

	public function test_a_batch_of_two_accounts_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );

		$this->writer()->upsert_members(
			[ self::member( '11' ), self::member( '12', Status_Map::NEW, '', 1, 2 ) ],
			new Status_Map()
		);
	}

	private function writer(): Registry_Order_Writer {
		$wc_order = \Mockery::mock( '\WC_Order' );
		$wc_order->shouldReceive( 'get_id' )->andReturn( 700 );
		$wc_order->shouldReceive( 'get_status' )->andReturn( 'processing' );

		$store = \Mockery::mock( Order_Store::class );
		$store->shouldReceive( 'find' )->andReturn( null );
		$store->shouldReceive( 'create' )->andReturn( $wc_order );
		$store->shouldReceive( 'get' )->andReturn( $wc_order );
		$store->shouldReceive( 'is_provisional' )->andReturn( false );
		$store->shouldReceive( 'update' )->andReturnUsing(
			function ( \WC_Order $order, Order_DTO $dto, string $status, array $members, bool $created ): void {
				$this->written[] = [
					'dto'     => $dto,
					'status'  => $status,
					'created' => $created,
				];
			}
		);

		return new Registry_Order_Writer(
			new Order_Registry( $this->db, Sqlite_Tables::table( 'postings' ) ),
			$store,
			static function (): string {
				return 'wc-processing';
			}
		);
	}

	private static function member( string $id, string $canonical = Status_Map::NEW, string $updated_at = '', int $quantity = 1, int $account = 1, string $group = 'cart-1' ): Order_DTO {
		$line  = new Order_Line( 'tee|M', [ 'item' => 1 ], $quantity, Money::from_string( '100.00', 'RUB' ), 'Футболка' );
		$dates = '' === $updated_at ? [] : [ 'updated_at' => $updated_at ];

		return new Order_DTO( $account, $id, $group, $canonical, $canonical, [ $line ], [], null, $dates );
	}

	private static function delivered( string $id, string $updated_at, string $recipient ): Order_DTO {
		return self::member( $id, Status_Map::NEW, $updated_at )
			->with_scheme( 'dbs' )
			->with_delivery( ( new Seller_Delivery( 'Тест', 'Доставка Тест' ) )->with_recipient( $recipient ) );
	}

	/**
	 * @param Order_DTO $order Order.
	 * @return string[]
	 */
	private static function units_of_lines( Order_DTO $order ): array {
		return array_map(
			static function ( Order_Line $line ): string {
				return $line->unit_id();
			},
			$order->lines()
		);
	}

	/**
	 * @param Order_DTO[] $units Units.
	 * @return string[]
	 */
	private static function ids( array $units ): array {
		return array_map(
			static function ( Order_DTO $unit ): string {
				return $unit->external_id();
			},
			$units
		);
	}
}
