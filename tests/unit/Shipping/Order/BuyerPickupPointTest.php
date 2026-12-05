<?php
/**
 * Unit tests for the «Pickup point» block of the order e-mails (#2230).
 *
 * @package Woodev\Tests\Unit\Shipping\Order
 */

namespace Woodev\Tests\Unit\Shipping\Order;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Admin\Orders\{Orders_Provider, Orders_Registry};
use Woodev\Framework\Shipping\Order\{Buyer_Pickup_Point, Shipping_Order_Handler};
use Woodev\Framework\Shipping\Pickup\Pickup_Handler;
use Woodev\Framework\Shipping\Shipping_Plugin;
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 4 ) . '/woodev/compatibility/class-plugin-compatibility.php';
require_once dirname( __DIR__, 4 ) . '/woodev/compatibility/class-order-compatibility.php';
require_once __DIR__ . '/tracking-order-fakes.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 * @covers \Woodev\Framework\Shipping\Order\Buyer_Pickup_Point
 */
final class BuyerPickupPointTest extends TestCase {

	use Fakes_Tracking_Orders;

	protected function setUp(): void {
		parent::setUp();
		$this->fake_tracking_orders();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		// Prints the REAL templates, so the markup and its escaping are what is asserted.
		Functions\when( 'wc_get_template' )->alias(
			static function ( string $name, array $args, string $template_path, string $default_path ) {
				extract( $args ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
				include $default_path . $name;
			}
		);

		$this->register_carrier( '_point' );
	}

	/**
	 * @param string $point_key the provider's `pickup_point_meta_key`.
	 * @param mixed  $plugin    the owning plugin, if any.
	 */
	private function register_carrier( string $point_key, $plugin = null ): void {
		Orders_Registry::instance()->reset_for_tests();
		Orders_Registry::instance()->register_provider(
			Orders_Provider::create( 'test', 'Перевозчик', '_marker', [ 'test_shipping' ], [ 'pickup_point_meta_key' => $point_key ] ),
			$plugin
		);
	}

	/**
	 * A carrier plugin whose real pickup handler keeps the full point under `$snapshot_key`, beside the
	 * scalar id under the `$field_id` meta.
	 */
	private function carrier_plugin( string $field_id, string $snapshot_key ): Shipping_Plugin {
		$handler  = ( new \ReflectionClass( Pickup_Handler::class ) )->newInstanceWithoutConstructor();
		$settings = [
			'field_id'            => $field_id,
			'order_handler'       => new Shipping_Order_Handler( [ 'pickup_point' => $snapshot_key ] ),
			'point_field_logical' => 'pickup_point',
		];

		foreach ( $settings as $name => $value ) {
			$property = new \ReflectionProperty( Pickup_Handler::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $handler, $value );
		}

		$plugin = \Mockery::mock( Shipping_Plugin::class );
		$plugin->shouldReceive( 'get_pickup_handler' )->andReturn( $handler );

		return $plugin;
	}

	/** @return array<string,array{0:string,1:string}> the scalar key, the snapshot key. */
	public function scalar_carrier_provider(): array {
		return [
			'CDEK'   => [ 'cdek_pickup_point', '_wc_edostavka_pickup_point_data' ],
			'Yandex' => [ '_yandex_delivery_destination_station_id', '_yandex_delivery_pickup_point_data' ],
		];
	}

	/**
	 * @dataProvider scalar_carrier_provider
	 */
	public function test_a_scalar_carrier_prints_its_snapshot_while_the_id_matches( string $scalar, string $snapshot ): void {
		$this->register_carrier( $scalar, $this->carrier_plugin( $scalar, $snapshot ) );
		$point = [ 'id' => 'MSK1', 'name' => 'ПВЗ 1', 'address' => 'Тверская, 1' ];

		$this->assertStringContainsString( 'Тверская, 1', $this->printed( [ '_marker' => '1', $scalar => 'MSK1', $snapshot => $point ], false ) );
		$this->assertSame( '', $this->printed( [ '_marker' => '1', $scalar => 'MSK2', $snapshot => $point ], false ), 'stale snapshot' );
		$this->assertSame( '', $this->printed( [ '_marker' => '1', $snapshot => $point ], false ), 'switched to courier' );
	}

	protected function tearDown(): void {
		Orders_Registry::instance()->reset_for_tests();
		parent::tearDown();
	}

	/**
	 * @param array<string,mixed> $meta order meta.
	 */
	private function printed( array $meta, bool $plain ): string {
		$this->meta = $meta;
		ob_start();
		Buyer_Pickup_Point::instance()->render( $this->tracking_order(), false, $plain );

		return (string) ob_get_clean();
	}

	public function test_html_block_names_the_point_and_escapes_it(): void {
		$out = $this->printed( [ '_marker' => '1', '_point' => [ 'name' => 'ПВЗ <b>1</b>', 'address' => 'Тверская, 1' ] ], false );

		$this->assertStringContainsString( '<h2>Pickup point</h2>', $out );
		$this->assertStringContainsString( 'Тверская, 1', $out );
		$this->assertStringNotContainsString( '<b>1</b>', $out );
	}

	public function test_plain_block_has_no_markup(): void {
		$out = $this->printed( [ '_marker' => '1', '_point' => [ 'name' => 'ПВЗ 1', 'address' => 'Тверская, 1' ] ], true );

		$this->assertSame( "\nPickup point\nПВЗ 1\nТверская, 1\n\n", $out );
	}

	public function test_nothing_without_a_point_address(): void {
		$this->assertSame( '', $this->printed( [ '_marker' => '1' ], false ) );
		$this->assertSame( '', $this->printed( [ '_marker' => '1', '_point' => 'CODE-1' ], false ) );
		$this->assertSame( '', $this->printed( [ '_point' => [ 'address' => 'Тверская, 1' ] ], false ) );
	}
}
