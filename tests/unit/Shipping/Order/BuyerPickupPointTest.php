<?php
/**
 * Unit tests for the «Pickup point» block of the order e-mails (#2230).
 *
 * @package Woodev\Tests\Unit\Shipping\Order
 */

namespace Woodev\Tests\Unit\Shipping\Order;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Admin\Orders\{Orders_Provider, Orders_Registry};
use Woodev\Framework\Shipping\Order\Buyer_Pickup_Point;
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

		Orders_Registry::instance()->register_provider(
			Orders_Provider::create( 'test', 'Перевозчик', '_marker', [ 'test_shipping' ], [ 'pickup_point_meta_key' => '_point' ] )
		);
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
