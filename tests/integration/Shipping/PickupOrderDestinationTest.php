<?php
/**
 * Integration: the chosen pickup point's address reaches the placed order and its e-mails (#2230).
 *
 * Real `WC_Order`s (classic and block checkout entry points) through the real
 * {@see Pickup_Handler}, with the «Подстановка адреса» setting off (the order holds the buyer's
 * own address, or none) and on (the browser already wrote the point's), in the shop WooCommerce
 * ships to the billing address and in the default one. The handler is built here, unregistered,
 * so its offline point source and its selection are this test's own.
 *
 * @package Woodev\Tests\Integration\Shipping
 * @since   2.1.41
 */

namespace Woodev\Tests\Integration\Shipping;

use Woodev\Framework\Shipping\Admin\Orders\Orders_Registry;
use Woodev\Framework\Shipping\Pickup\{Pickup_Handler, Pickup_Point, Point_Query, Point_Source, Selection_Scope};
use Woodev\Framework\Shipping\Map\Yandex_Map_Provider;
use Woodev\Tests\Integration\TestCase;

class PickupOrderDestinationTest extends TestCase {

	private const METHOD_ID = 'woodev_test_shipping';
	private const FIELD     = 'carrier_pickup_point';
	private const POINT_ID  = 'PVZ-2230';

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\Woodev_Test_Shipping_Method_Plugin' ) ) {
			$this->markTestSkipped( 'The test-shipping fixture plugin is not loaded.' );
		}

		update_option( 'woocommerce_ship_to_destination', 'billing_only' );

		if ( null === WC()->session ) {
			WC()->initialize_session();
		}
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = [];

		Orders_Registry::instance()->reset_for_tests();

		parent::tearDown();
	}

	/** @return array<string,array{0:string,1:bool}> */
	public function checkout_provider(): array {
		return [
			'classic, replacement off' => [ 'classic', false ],
			'classic, replacement on'  => [ 'classic', true ],
			'block, replacement off'   => [ 'block', false ],
			'block, replacement on'    => [ 'block', true ],
		];
	}

	/**
	 * A billing-only order names the point's street and postcode in both addresses; the city is
	 * the point's on the classic checkout and the buyer's own on the block one.
	 *
	 * @dataProvider checkout_provider
	 * @param string $checkout `classic` or `block`.
	 * @param bool   $replaced whether the browser's replacement already wrote the point.
	 * @return void
	 */
	public function test_a_billing_only_order_names_the_point( string $checkout, bool $replaced ): void {
		$address = $replaced
			? [ 'address_1' => 'Невский пр., 1', 'postcode' => '190000', 'city' => 'Санкт-Петербург' ]
			: [ 'address_1' => '', 'postcode' => '', 'city' => 'Санкт-Петербург' ];
		$order   = $this->order( $address, $address );

		$this->place( $checkout, $order );

		$fresh = wc_get_order( $order->get_id() );
		foreach ( [ 'billing', 'shipping' ] as $type ) {
			$this->assertSame( 'Невский пр., 1', $fresh->{"get_{$type}_address_1"}() );
			$this->assertSame( '190000', $fresh->{"get_{$type}_postcode"}() );
			$this->assertSame( 'Санкт-Петербург', $fresh->{"get_{$type}_city"}() );
		}
	}

	/**
	 * @dataProvider checkout_provider
	 * @param string $checkout `classic` or `block`.
	 * @param bool   $replaced unused here: a distinct billing address is distinct either way.
	 * @return void
	 */
	public function test_a_distinct_billing_address_is_kept( string $checkout, bool $replaced ): void {
		update_option( 'woocommerce_ship_to_destination', 'billing' );

		$order = $this->order(
			[ 'address_1' => 'Юридический адрес, 7', 'postcode' => '101000', 'city' => 'Москва' ],
			[ 'address_1' => $replaced ? 'Невский пр., 1' : 'ул. Ленина, 5', 'postcode' => '190000', 'city' => 'Санкт-Петербург' ]
		);

		$this->place( $checkout, $order );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'Невский пр., 1', $fresh->get_shipping_address_1() );
		$this->assertSame( 'Юридический адрес, 7', $fresh->get_billing_address_1() );
		$this->assertSame( '101000', $fresh->get_billing_postcode() );
	}

	/**
	 * Shipping to the billing address: stale shipping meta does not keep billing off the point,
	 * and the buyer's flat does not stay beside the point's street.
	 *
	 * @dataProvider checkout_provider
	 * @param string $checkout `classic` or `block`.
	 * @param bool   $replaced unused here.
	 * @return void
	 */
	public function test_billing_only_writes_billing_past_stale_shipping_meta( string $checkout, bool $replaced ): void {
		$order = $this->order(
			[ 'address_1' => 'ул. Ленина, 5', 'address_2' => 'кв. 42', 'city' => 'Москва' ],
			[ 'address_1' => 'старый адрес', 'state' => 'MOW' ]
		);

		$this->place( $checkout, $order );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'Невский пр., 1', $fresh->get_billing_address_1() );
		$this->assertSame( '', $fresh->get_billing_address_2() );
		$this->assertSame( 'Невский пр., 1', $fresh->get_shipping_address_1() );
	}

	/** @return array<string,array{0:string,1:bool}> */
	public function email_provider(): array {
		return [
			'new order, HTML'        => [ 'WC_Email_New_Order', false ],
			'new order, plain'       => [ 'WC_Email_New_Order', true ],
			'processing order, HTML' => [ 'WC_Email_Customer_Processing_Order', false ],
			'processing order, plain' => [ 'WC_Email_Customer_Processing_Order', true ],
		];
	}

	/**
	 * Both the shop's and the buyer's e-mail carry the pickup-point block.
	 *
	 * @dataProvider email_provider
	 * @param string $class email class.
	 * @param bool   $plain plain text.
	 * @return void
	 */
	public function test_the_order_emails_name_the_point( string $class, bool $plain ): void {
		Orders_Registry::instance()->reset_for_tests();
		$method = new \ReflectionMethod( \Woodev_Test_Shipping_Method_Plugin::instance(), 'init_test_shipping_orders_page' );
		$method->setAccessible( true );
		$method->invoke( \Woodev_Test_Shipping_Method_Plugin::instance() );

		$order = $this->order( [], [] );
		$order->update_meta_data( '_woodev_test_shipping_marker', '1' );
		$order->update_meta_data( '_woodev_test_shipping_pickup_point', $this->point()->to_array() );
		$order->save();

		$mailer = WC()->mailer();

		// The mailer is a process-wide singleton that hooked the order table once; WP_UnitTestCase restores the
		// hooks between tests, so a mailer built by an earlier test no longer prints the table.
		if ( false === has_action( 'woocommerce_email_order_details', [ $mailer, 'order_details' ] ) ) {
			add_action( 'woocommerce_email_order_details', [ $mailer, 'order_details' ], 10, 4 );
		}

		$email         = $mailer->get_emails()[ $class ];
		$email->object = $order;
		$content       = $plain ? $email->get_content_plain() : $email->get_content_html();

		$this->assertStringContainsString( 'ПВЗ на Невском', $content );
		$this->assertStringContainsString( '190000, Санкт-Петербург, Невский пр., 1', $content );
	}

	/**
	 * @param array<string,string> $billing  billing address fields.
	 * @param array<string,string> $shipping shipping address fields.
	 * @return \WC_Order
	 */
	private function order( array $billing, array $shipping ): \WC_Order {
		$order = wc_create_order();
		$order->set_address( $billing + [ 'country' => 'RU' ], 'billing' );
		$order->set_address( $shipping + [ 'country' => 'RU' ], 'shipping' );

		$line = new \WC_Order_Item_Shipping();
		$line->set_method_id( self::METHOD_ID );
		$line->set_instance_id( 3 );
		$line->set_method_title( 'Тестовая доставка' );
		$order->add_item( $line );
		$order->save();

		return $order;
	}

	/**
	 * Runs one checkout's order-processed callback on an order.
	 *
	 * @param string    $checkout `classic` or `block`.
	 * @param \WC_Order $order    the saved order.
	 * @return void
	 */
	private function place( string $checkout, \WC_Order $order ): void {
		$scope   = $this->scope();
		$handler = new Pickup_Handler(
			'woodev-test-destination',
			self::FIELD,
			$this->source(),
			new Yandex_Map_Provider( 'FIXTURE-FAKE-YANDEX-KEY' ),
			[
				'center' => [ 55.75, 37.61 ],
				'zoom'   => 10,
			],
			null,
			null,
			[],
			'#000000',
			'',
			true,
			false,
			$scope
		);

		if ( 'classic' === $checkout ) {
			$_POST = [ self::FIELD => self::POINT_ID ];
			$handler->handle_checkout_order_processed( $order->get_id(), [], $order );

			return;
		}

		( new \Woodev\Framework\Shipping\Pickup\Pickup_Selection( $scope ) )->remember( 'spb', 'pvz', self::POINT_ID );
		$handler->handle_store_api_order_processed( $order );
	}

	private function point(): Pickup_Point {
		return Pickup_Point::from_array(
			[
				'id'            => self::POINT_ID,
				'name'          => 'ПВЗ на Невском',
				'lat'           => 59.93,
				'lng'           => 30.33,
				'address'       => '190000, Санкт-Петербург, Невский пр., 1',
				'short_address' => 'Невский пр., 1',
				'locality'      => 'Санкт-Петербург',
				'postal_code'   => '190000',
				'type'          => [
					'code'  => 'pvz',
					'label' => 'ПВЗ',
				],
			]
		);
	}

	private function source(): Point_Source {
		return new class( $this->point() ) implements Point_Source {
			private Pickup_Point $point;

			public function __construct( Pickup_Point $point ) {
				$this->point = $point;
			}

			public function get_strategy(): string {
				return Point_Source::STRATEGY_BULK;
			}

			public function fetch_points( Point_Query $query ): array {
				return [ $this->point ];
			}

			public function fetch_details( string $point_id ): ?Pickup_Point {
				return $this->point;
			}
		};
	}

	private function scope(): Selection_Scope {
		return new class() implements Selection_Scope {
			public function session_key(): string {
				return 'woodev_test_destination_selection';
			}

			public function locality_for_point( Pickup_Point $point ): string {
				return 'spb';
			}

			public function current_locality(): string {
				return 'spb';
			}

			public function type_for_method( string $method_id ): ?string {
				return 'woodev_test_shipping' === $method_id ? 'pvz' : null;
			}
		};
	}
}
