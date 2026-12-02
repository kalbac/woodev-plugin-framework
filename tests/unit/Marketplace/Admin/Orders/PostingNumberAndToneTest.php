<?php
/**
 * What the «Заказы» table shows for a posting of a grouped marketplace: its number and the tone of its status.
 *
 * @package Woodev\Tests\Unit\Marketplace\Admin\Orders
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Orders;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Order\Order_Canceller;
use Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Definition;
use Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Filter;
use Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Reader;
use Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Rows;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Numbers;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Status_Tones;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Sqlite_Wpdb;
use Woodev\Tests\Unit\TestCase;

/**
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Rows
 * @covers \Woodev\Framework\Marketplace\Admin\Pages\Orders\Site_Orders_Reader
 */
final class PostingNumberAndToneTest extends TestCase {
	private const KEY     = 'a1b2c3:warehouse-7';
	private const MEMBERS = '{"8801":{"status_raw":"new"},"8802":{"status_raw":"new"}}';

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wc_price' )->justReturn( '0' );
		Functions\when( 'wp_date' )->justReturn( '' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'wc_get_order_status_name' )->returnArg();
	}

	public function test_the_posting_column_shows_the_key_unless_the_adapter_names_a_number(): void {
		$this->assertSame( self::KEY, $this->cells( new Site_Orders_Rows( [], '__return_true', '__return_false' ) )['posting'] );
		$this->assertSame( '8801, 8802', $this->cells( $this->rows_with_numbers( '8801, 8802' ) )['posting'] );
		$this->assertSame( self::KEY, $this->cells( $this->rows_with_numbers( '  ' ) )['posting'], 'An empty answer shows the key.' );
	}

	public function test_the_adapter_is_given_the_key_and_the_members_of_the_row(): void {
		$asked  = [];
		$number = new class( $asked ) implements Posting_Numbers {
			/** @var array<int,mixed> */
			private $asked;

			/** @param array<int,mixed> $asked Calls. */
			public function __construct( array &$asked ) {
				$this->asked = &$asked;
			}

			public function posting_column_text( string $external_key, array $member_ids ): string {
				$this->asked[] = [ $external_key, $member_ids ];

				return implode( ', ', $member_ids );
			}
		};

		$this->cells( new Site_Orders_Rows( [], '__return_true', '__return_false', null, null, [], null, $number ) );

		$this->assertSame( [ [ self::KEY, [ '8801', '8802' ] ] ], $asked );
	}

	public function test_the_adapter_gives_the_badge_its_tone_and_the_framework_fills_the_rest(): void {
		$rows = new Site_Orders_Rows( [], '__return_true', '__return_false', $this->tones( [ 'complete/sold' => 'success' ] ) );

		$this->assertSame( 'success', $this->badge( $rows, 'complete/sold' )['tone'], 'The adapter\'s tone.' );
		$this->assertSame( 'warning', $this->badge( $rows, 'new' )['tone'], 'A code the adapter says nothing about keeps the shared map.' );
		$this->assertSame( 'neutral', $this->badge( $rows, 'new/waiting' )['tone'] );
	}

	public function test_a_tone_that_is_not_a_badge_tone_is_ignored(): void {
		$rows = new Site_Orders_Rows( [], '__return_true', '__return_false', $this->tones( [ 'new' => 'purple' ] ) );

		$this->assertSame( 'warning', $this->badge( $rows, 'new' )['tone'] );
	}

	public function test_one_adapter_can_cancel_and_name_its_posting_numbers(): void {
		$adapter = new class() implements Order_Canceller, Posting_Numbers {
			public function posting_number( \WC_Order $order ): string {
				return 'cancel-number';
			}

			public function posting_column_text( string $external_key, array $member_ids ): string {
				return 'column-text';
			}

			public function is_finished( \WC_Order $order ): bool {
				return false;
			}

			public function reasons( Account $account, string $posting_number ): array {
				return [];
			}

			public function other_reason_id(): int {
				return 0;
			}

			public function cancel( Account $account, string $posting_number, int $reason_id, string $message ): array {
				return [];
			}

			public function queue_refresh( Account $account, string $posting_number ): void {
			}
		};

		$this->assertSame( 'column-text', $adapter->posting_column_text( self::KEY, [] ) );
		$this->assertSame( 'cancel-number', $adapter->posting_number( Mockery::mock( \WC_Order::class ) ) );
	}

	public function test_a_column_that_shows_the_adapters_text_does_not_sort_by_the_key(): void {
		$default = Site_Orders_Definition::build( [], [], [ 'open' ] );
		$custom  = Site_Orders_Definition::build( [], [], [ 'open' ], null, null, null, false, [], false );
		$sort_of = static function ( array $definition ): array {
			return array_column( array_filter( $definition['columns'], static function ( array $column ): bool {
				return 'posting' === $column['id'];
			} ), 'sort_key' );
		};

		$this->assertSame( [ 'date', 'order', 'posting', 'status', 'total' ], $default['sorts']['keys'] );
		$this->assertSame( [ 'posting' ], $sort_of( $default ), 'Without the interface the column sorts by the key, as before.' );
		$this->assertSame( [ 'date', 'order', 'status', 'total' ], $custom['sorts']['keys'] );
		$this->assertSame( [], $sort_of( $custom ) );
	}

	public function test_the_rows_tell_whether_the_posting_column_shows_the_adapters_text(): void {
		$this->assertFalse( ( new Site_Orders_Rows( [], '__return_true', '__return_false' ) )->has_posting_numbers() );
		$this->assertTrue( $this->rows_with_numbers( 'x' )->has_posting_numbers() );
	}

	public function test_the_reader_lists_the_member_ids_and_finds_a_row_by_one_of_them(): void {
		$db = new Sqlite_Wpdb();
		Sqlite_Tables::install( $db );
		$shop = new Orders_Shop( $db, true );
		$shop->order( 301, 'wc-processing', '2026-11-01 10:00:00', 100.0, Orders_Shop::ACCOUNT, self::KEY, 'new', false );
		$shop->order( 302, 'wc-processing', '2026-11-02 10:00:00', 100.0, Orders_Shop::ACCOUNT, 'single', 'new', false );
		$db->query( "UPDATE " . Sqlite_Tables::table( 'postings' ) . " SET members = '" . self::MEMBERS . "' WHERE external_key = '" . self::KEY . "'" );

		$finding = new Site_Orders_Reader( $db, Sqlite_Tables::table( 'postings' ), $shop->storage(), true );
		$plain   = new Site_Orders_Reader( $db, Sqlite_Tables::table( 'postings' ), $shop->storage() );
		$search  = static function ( string $text ): Site_Orders_Filter {
			return new Site_Orders_Filter( Orders_Shop::ACCOUNT, '', '', '', '', $text );
		};

		$this->assertSame( [ 301 ], array_column( $finding->page( $search( '8802' ), 1, 20 )['items'], 'order_id' ) );
		$this->assertSame( [], $finding->page( $search( '880' ), 1, 20 )['items'], 'A member id is matched whole, not as a piece of the stored JSON.' );
		$this->assertSame( [], $plain->page( $search( '8802' ), 1, 20 )['items'], 'An adapter that shows the key searches the key.' );

		$items = array_column( $finding->page( new Site_Orders_Filter( Orders_Shop::ACCOUNT ), 1, 20 )['items'], 'member_ids', 'order_id' );

		$this->assertSame( [ '8801', '8802' ], $items[301] );
		$this->assertSame( [], $items[302], 'A one-order posting has no members.' );
	}

	/**
	 * @param Site_Orders_Rows $rows Rows.
	 * @return array<string,mixed>
	 */
	private function cells( Site_Orders_Rows $rows ): array {
		$order = Mockery::mock( \WC_Order::class )->shouldIgnoreMissing( '' );
		$order->shouldReceive( 'get_order_number' )->andReturn( '9' );
		$order->shouldReceive( 'get_date_created' )->andReturn( null );
		$order->shouldReceive( 'get_total' )->andReturn( '0' );

		$item = [
			'order_id'     => 9,
			'external_key' => self::KEY,
			'status_raw'   => 'new',
			'is_terminal'  => false,
			'claim_until'  => '',
			'scheme'       => '',
			'member_ids'   => [ '8801', '8802' ],
		];

		return $rows->row( 1, $item, $order, [ 'processes' => [] ] )['cells'];
	}

	/**
	 * @param Site_Orders_Rows $rows   Rows.
	 * @param string           $status The marketplace's status.
	 * @return array{label:string,tone:string}
	 */
	private function badge( Site_Orders_Rows $rows, string $status ): array {
		$order = Mockery::mock( \WC_Order::class )->shouldIgnoreMissing( '' );
		$order->shouldReceive( 'get_order_number' )->andReturn( '9' );
		$order->shouldReceive( 'get_date_created' )->andReturn( null );
		$order->shouldReceive( 'get_total' )->andReturn( '0' );

		$item = [
			'order_id'     => 9,
			'external_key' => self::KEY,
			'status_raw'   => $status,
			'is_terminal'  => false,
		];

		return $rows->row( 1, $item, $order, [ 'processes' => [] ] )['cells']['status'][0]['value'];
	}

	/**
	 * @param string $text What the adapter says.
	 * @return Site_Orders_Rows
	 */
	private function rows_with_numbers( string $text ): Site_Orders_Rows {
		$number = new class( $text ) implements Posting_Numbers {
			/** @var string */
			private $text;

			public function __construct( string $text ) {
				$this->text = $text;
			}

			public function posting_column_text( string $external_key, array $member_ids ): string {
				return $this->text;
			}
		};

		return new Site_Orders_Rows( [], '__return_true', '__return_false', null, null, [], null, $number );
	}

	/**
	 * @param array<string,string> $tones Status => tone.
	 * @return Posting_Status_Tones
	 */
	private function tones( array $tones ): Posting_Status_Tones {
		return new class( $tones ) implements Posting_Status_Tones {
			/** @var array<string,string> */
			private $tones;

			/** @param array<string,string> $tones Status => tone. */
			public function __construct( array $tones ) {
				$this->tones = $tones;
			}

			public function posting_status_name( string $status ): string {
				return '';
			}

			public function posting_status_tone( string $status ): string {
				return $this->tones[ $status ] ?? '';
			}
		};
	}
}
