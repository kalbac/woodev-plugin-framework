<?php
/**
 * Unit: the {@see \Woodev\Framework\Shipping\Order\Action_Result} that
 * `Abstract_Shipment_Handler::export()` / `cancel()` return (card #872).
 *
 * Pins two things:
 *  1. a carrier failure's text rides on the result (secrets redacted), and a response
 *     with no id is a failure with NO text (#860);
 *  2. the carrier's text is for the MERCHANT only (#608/#610) — the handler never
 *     writes it to the order (meta, note, customer-visible or not), and nothing
 *     outside the two merchant surfaces even names {@see Action_Result}.
 *
 * @package Woodev\Tests\Unit\Shipping\Order
 */

namespace {

	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-locality-key.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-location-record.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-location-scope.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/interface-location-provider.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/abstract-location-provider.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-popular-settlement-entry.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-popular-settlement-store.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-customer-location-store.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/location/class-location-provider-registry.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/api/interface-shipping-api.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/order/class-shipping-order-handler.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/order/class-action-result.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/api/class-api-exception.php';
	require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/order/abstract-shipment-handler.php';

	use Woodev\Framework\Shipping\Order\Abstract_Shipment_Handler;

	if ( ! class_exists( 'ActionResult_Test_Shipment_Handler' ) ) {
		/**
		 * Minimal concrete subclass; the extractor hands back a test-controlled id.
		 */
		class ActionResult_Test_Shipment_Handler extends Abstract_Shipment_Handler {

			/** @var string what extract_carrier_order_id() returns */
			public string $next_carrier_order_id = 'CARRIER-1';

			protected function extract_carrier_order_id( \Woodev_API_Response $response ): string {
				return $this->next_carrier_order_id;
			}

			protected function acquire_export_lock( int $order_id ): bool {
				return true;
			}

			protected function release_export_lock( int $order_id ): void {}

			protected function fresh_order( \WC_Order $order ): \WC_Order {
				return $order;
			}
		}
	}
}

namespace Woodev\Tests\Unit\Shipping\Order {

	use Mockery;
	use Woodev\Framework\Shipping\Location\Location_Provider_Registry;
	use Woodev\Framework\Shipping\Location\Popular_Settlement_Store;
	use Woodev\Framework\Shipping\Order\Action_Result;
	use Woodev\Framework\Shipping\Order\Shipping_Order_Handler;
	use Woodev\Tests\Unit\TestCase;

	/**
	 * @covers \Woodev\Framework\Shipping\Order\Action_Result
	 * @covers \Woodev\Framework\Shipping\Order\Abstract_Shipment_Handler::export
	 * @covers \Woodev\Framework\Shipping\Order\Abstract_Shipment_Handler::cancel
	 */
	final class AbstractShipmentHandlerActionResultTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();

			// the export and the prefill read the shop currency (#2209); none named = nothing to convert
			\Brain\Monkey\Functions\when( 'get_option' )->justReturn( false );

			Location_Provider_Registry::instance()->reset_for_tests();
		}

		protected function tearDown(): void {
			Location_Provider_Registry::instance()->reset_for_tests();

			parent::tearDown();
		}

		/**
		 * @param mixed $api           a Shipping_API mock
		 * @param mixed $order_handler a Shipping_Order_Handler mock
		 */
		private function handler( $api, $order_handler ): \ActionResult_Test_Shipment_Handler {
			return new \ActionResult_Test_Shipment_Handler(
				$api,
				$order_handler,
				'test',
				Mockery::mock( Popular_Settlement_Store::class )
			);
		}

		private function failing_api( string $method, string $text ) {
			$api = Mockery::mock( '\Woodev\Framework\Shipping\Api\Shipping_API' );
			$api->shouldReceive( $method )->andThrow( new \Woodev_API_Exception( $text ) );

			return $api;
		}

		/** #2209: the order's amounts are the buyer's, and the carrier would collect them as the shop's. */
		public function test_a_cash_on_delivery_order_in_another_currency_never_reaches_the_carrier(): void {
			\Brain\Monkey\Functions\when( 'get_option' )->justReturn( 'RUB' );

			$api = Mockery::mock( '\Woodev\Framework\Shipping\Api\Shipping_API' );
			$api->shouldNotReceive( 'create_order' );

			$order = Mockery::mock( '\WC_Order' );
			$order->shouldReceive( 'get_id' )->andReturn( 7 );
			$order->shouldReceive( 'get_currency' )->andReturn( 'USD' );
			$order->shouldReceive( 'get_payment_method' )->andReturn( 'cod' );
			$order->shouldReceive( 'get_shipping_methods' )->andReturn( [] );
			$order->shouldReceive( 'get_meta' )->andReturn( '' );

			$order_handler = Mockery::mock( Shipping_Order_Handler::class )->shouldIgnoreMissing( '' );

			$result = $this->handler( $api, $order_handler )->export( $order );

			$this->assertFalse( $result->is_success() );
			$this->assertStringContainsString( 'оплатой при получении', $result->get_message() );
		}

		// ----- the value object -----

		public function test_success_and_failure_carry_their_parts(): void {
			$ok = Action_Result::success( 'CARRIER-1', 'Принято' );

			$this->assertTrue( $ok->is_success() );
			$this->assertSame( 'CARRIER-1', $ok->get_carrier_order_id() );
			$this->assertSame( 'Принято', $ok->get_message() );

			$failed = Action_Result::failure( 'Неверный индекс получателя' );

			$this->assertFalse( $failed->is_success() );
			$this->assertSame( '', $failed->get_carrier_order_id() );
			$this->assertSame( 'Неверный индекс получателя', $failed->get_message() );
		}

		public function test_merchant_message_prefixes_the_carrier_name_and_falls_back_when_there_is_no_text(): void {
			$this->assertSame(
				'СДЭК: Неверный индекс получателя',
				Action_Result::failure( 'Неверный индекс получателя' )->merchant_message( 'СДЭК', 'generic' )
			);
			$this->assertSame( 'generic', Action_Result::failure()->merchant_message( 'СДЭК', 'generic' ) );
			$this->assertSame( 'generic', Action_Result::failure( "  \n" )->merchant_message( 'СДЭК', 'generic' ), 'whitespace is no text' );
			$this->assertSame( 'Только текст', Action_Result::failure( 'Только текст' )->merchant_message( '', 'generic' ) );
		}

		// ----- the handler carries the carrier's text -----

		public function test_a_failed_export_carries_the_carriers_text_and_is_not_retried(): void {
			$order_handler = Mockery::mock( Shipping_Order_Handler::class );
			$order_handler->shouldReceive( 'get' )->andReturn( '' );
			$order_handler->shouldNotReceive( 'set' );

			$order = Mockery::mock( '\WC_Order' );
			$order->shouldReceive( 'get_id' )->andReturn( 55 );
			$order->shouldReceive( 'get_meta' )->andReturn( '' ); // no retry attempt has ever been counted.

			$result = $this->handler( $this->failing_api( 'create_order', 'Неверный индекс получателя' ), $order_handler )
				->export( $order );

			$this->assertFalse( $result->is_success() );
			$this->assertSame( 'Неверный индекс получателя', $result->get_message() );
		}

		public function test_a_failed_cancel_carries_the_carriers_text(): void {
			$order_handler = Mockery::mock( Shipping_Order_Handler::class );
			$order_handler->shouldReceive( 'get' )->andReturn( 'CARRIER-1' );
			$order_handler->shouldNotReceive( 'set' );

			$result = $this->handler( $this->failing_api( 'cancel_order', 'Заказ уже передан курьеру' ), $order_handler )
				->cancel( Mockery::mock( '\WC_Order' ) );

			$this->assertFalse( $result->is_success() );
			$this->assertSame( 'Заказ уже передан курьеру', $result->get_message() );
		}

		public function test_a_secret_echoed_in_the_carriers_text_is_redacted(): void {
			$order_handler = Mockery::mock( Shipping_Order_Handler::class );
			$order_handler->shouldReceive( 'get' )->andReturn( 'CARRIER-1' );

			$result = $this->handler( $this->failing_api( 'cancel_order', 'rejected api_key=LIVESECRET' ), $order_handler )
				->cancel( Mockery::mock( '\WC_Order' ) );

			$this->assertSame( 'rejected api_key=[REDACTED]', $result->get_message() );
		}

		// ----- merchant-only: the buyer never receives the carrier's text -----

		/**
		 * A failed export writes NOTHING to the order — no meta through the order handler, no
		 * order note (customer-visible or private), no direct meta write. So the carrier's
		 * wording cannot reach an email, «Мой аккаунт» or the order-received page (#608/#610).
		 */
		public function test_a_failed_export_writes_nothing_to_the_order(): void {
			$order_handler = Mockery::mock( Shipping_Order_Handler::class );
			$order_handler->shouldReceive( 'get' )->andReturn( '' );
			$order_handler->shouldNotReceive( 'set' );

			$order = Mockery::mock( '\WC_Order' );
			$order->shouldReceive( 'get_id' )->andReturn( 55 );
			$order->shouldReceive( 'get_meta' )->andReturn( '' ); // no retry attempt has ever been counted.
			$order->shouldNotReceive( 'add_order_note' );
			$order->shouldNotReceive( 'update_meta_data' );
			$order->shouldNotReceive( 'set_customer_note' );
			$order->shouldNotReceive( 'save' );

			$this->handler( $this->failing_api( 'create_order', 'Неверный индекс получателя' ), $order_handler )
				->export( $order );

			$this->addToAssertionCount( 1 ); // the shouldNotReceive() expectations are the assertion.
		}

		public function test_a_failed_cancel_writes_nothing_to_the_order(): void {
			$order_handler = Mockery::mock( Shipping_Order_Handler::class );
			$order_handler->shouldReceive( 'get' )->andReturn( 'CARRIER-1' );
			$order_handler->shouldNotReceive( 'set' );

			$order = Mockery::mock( '\WC_Order' );
			$order->shouldNotReceive( 'add_order_note' );
			$order->shouldNotReceive( 'update_meta_data' );
			$order->shouldNotReceive( 'set_customer_note' );

			$this->handler( $this->failing_api( 'cancel_order', 'Заказ уже передан курьеру' ), $order_handler )
				->cancel( $order );

			$this->addToAssertionCount( 1 );
		}

		/**
		 * Structural pin: `Action_Result` is a MERCHANT-surface type. Only the handler that
		 * builds it, the REST orders route that shows it and `Order_Actions` — the admin-only
		 * performer the orders page, the order-edit metabox (#1016) and the order wizard's
		 * immediate export (#974) all go through — and `Toolbar_Actions` (s164), the admin-only performer of a page-level
		 * action, may name it; a storefront / checkout / email /
		 * tracking file that starts to would be a path for the carrier's text to a buyer. The
		 * metabox receives the result from `Order_Actions::perform()` and only calls methods on
		 * it, so it does not name the type — and must not grow a dispatcher that builds one.
		 *
		 * `Order_Automation` (#1007) is the one background performer on the list: it writes the
		 * carrier's text of a refused cancellation to a PRIVATE order note (never a customer note),
		 * the same thing `Export_Retry::after_failure()` already does for the last export error.
		 */
		public function test_only_the_handler_and_the_merchant_surfaces_name_action_result(): void {
			$root    = dirname( __DIR__, 4 ) . '/woodev';
			$allowed = [
				'shipping-method/order/class-action-result.php',
				'shipping-method/order/abstract-shipment-handler.php',
				'shipping-method/rest-api/class-orders-controller.php',
				'shipping-method/admin/orders/class-order-actions.php',
				'shipping-method/admin/orders/class-toolbar-actions.php',
				'shipping-method/order/class-order-automation.php',
			];

			$found = [];

			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );

			foreach ( $iterator as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}

				// A whole word: `Settings_Action_Result` is another type.
				if ( preg_match( '/\bAction_Result\b/', (string) file_get_contents( $file->getPathname() ) ) ) {
					$found[] = ltrim( str_replace( [ $root, '\\' ], [ '', '/' ], $file->getPathname() ), '/' );
				}
			}

			// The class map lists the FQCN — it is a loader index, not a consumer.
			$found = array_values( array_diff( $found, [ 'class-map.php' ] ) );
			sort( $found );
			sort( $allowed );

			$this->assertSame( $allowed, $found );
		}
	}
}
