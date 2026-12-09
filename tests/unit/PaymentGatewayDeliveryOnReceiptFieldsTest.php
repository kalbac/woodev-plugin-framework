<?php
/**
 * «Доставка при получении» (#1475, card #2298): the gateway's two settings fields exist only for a gateway that
 * lists the feature, and only while a delivery that can collect its price on receipt exists.
 *
 * @package Woodev\Tests\Unit
 */

namespace {

	if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
		class WC_Payment_Gateway {}
	}
}

namespace Woodev\Tests\Unit {

	use Brain\Monkey\Functions;
	use Woodev\Framework\Shipping\Delivery_On_Receipt;
	use Woodev\Tests\Unit\Shipping\Woodev_Test_Shipping_Method_For_Rate_Cache;

	// the method probe and the `WC_Shipping_Method` stub live there; whichever file loads first defines them
	require_once __DIR__ . '/Shipping/ShippingRateCacheTest.php';

	/** A carrier that collects the delivery price on receipt. */
	class Woodev_Test_Collecting_Method_For_Gateway_Fields extends Woodev_Test_Shipping_Method_For_Rate_Cache {

		/** @return bool */
		public static function declares_delivery_on_receipt(): bool {
			return true;
		}
	}

	/** A gateway whose form is built by the production `init_form_fields()`; only the constructor is bypassed. */
	class Woodev_Test_Gateway_For_Delivery_On_Receipt_Fields extends \Woodev_Payment_Gateway {

		/** @var string */
		public $id = 'fields-gateway';

		/** @var string[] */
		public $supports = [];

		/** @var array */
		public $form_fields = [];

		/** @param string[] $supports the features the gateway lists. */
		public function __construct( array $supports ) {
			$this->supports = $supports;
		}

		/**
		 * @param string $feature feature.
		 * @return bool
		 */
		public function supports( $feature ) {
			return in_array( $feature, $this->supports, true );
		}

		/** @return string */
		public function get_payment_type() {
			return self::PAYMENT_TYPE_LOANS;
		}

		/** @return array the concrete gateway's own field. */
		protected function get_method_form_fields(): array {
			return [ 'own_field' => [ 'type' => 'text' ] ];
		}
	}

	/**
	 * @covers \Woodev_Payment_Gateway::init_form_fields
	 */
	final class PaymentGatewayDeliveryOnReceiptFieldsTest extends TestCase {

		/** @return void */
		protected function setUp(): void {
			parent::setUp();

			Functions\when( 'admin_url' )->returnArg( 1 );
			Functions\when( 'wp_hash' )->returnArg( 1 );
			Functions\when( 'sanitize_file_name' )->returnArg( 1 );
			Functions\when( 'apply_filters' )->returnArg( 2 );

			Delivery_On_Receipt::reset();
		}

		/** @return void */
		protected function tearDown(): void {
			Delivery_On_Receipt::reset();

			parent::tearDown();
		}

		/**
		 * @param string[] $supports the features the gateway lists.
		 * @return array<string, array> the form fields the production code built.
		 */
		private function fields( array $supports ): array {
			$gateway = new Woodev_Test_Gateway_For_Delivery_On_Receipt_Fields( $supports );
			$gateway->init_form_fields();

			return $gateway->form_fields;
		}

		/** @return void */
		private function declare_carrier(): void {
			Delivery_On_Receipt::declare_carriers( [ Woodev_Test_Collecting_Method_For_Gateway_Fields::class ] );
		}

		/** @return void */
		public function test_a_supporting_gateway_gets_the_switch_and_the_text_before_its_own_fields(): void {
			$this->declare_carrier();

			$fields = $this->fields( [ \Woodev_Payment_Gateway::FEATURE_DELIVERY_ON_RECEIPT ] );
			$keys   = array_keys( $fields );

			$this->assertSame( 'checkbox', $fields['delivery_on_receipt']['type'] );
			$this->assertSame( 'no', $fields['delivery_on_receipt']['default'] );
			$this->assertSame( 'textarea', $fields['delivery_on_receipt_notice']['type'] );
			$this->assertSame( Delivery_On_Receipt::default_notice(), $fields['delivery_on_receipt_notice']['default'] );
			$this->assertStringContainsString( '{сумма доставки}', $fields['delivery_on_receipt_notice']['default'] );
			$this->assertStringContainsString( '{сумма доставки}', $fields['delivery_on_receipt_notice']['description'] );

			$this->assertLessThan( array_search( 'own_field', $keys, true ), array_search( 'delivery_on_receipt_notice', $keys, true ) );
		}

		/** @return void */
		public function test_the_fields_are_absent_without_a_capable_carrier(): void {
			$fields = $this->fields( [ \Woodev_Payment_Gateway::FEATURE_DELIVERY_ON_RECEIPT ] );

			$this->assertArrayNotHasKey( 'delivery_on_receipt', $fields );
			$this->assertArrayNotHasKey( 'delivery_on_receipt_notice', $fields );
		}

		/** @return void */
		public function test_a_gateway_without_the_feature_keeps_its_form_exactly_as_it_was(): void {
			$without_carrier = $this->fields( [] );

			$this->declare_carrier();

			$this->assertSame( $without_carrier, $this->fields( [] ), 'a capable carrier changes nothing for it' );
			$this->assertSame( [ 'enabled', 'title', 'description', 'debug_mode', 'own_field' ], array_keys( $without_carrier ) );
		}
	}
}
