<?php
/**
 * Loading a gateway's settings must not create dynamic properties (PHP 8.2+ deprecation), issue #2309.
 *
 * @package Woodev\Tests\Unit
 */

namespace {

	if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
		class WC_Payment_Gateway {}
	}
}

namespace Woodev\Tests\Unit {

	/** A gateway whose settings are set directly; only the constructor is bypassed. */
	class Woodev_Test_Gateway_For_Load_Settings extends \Woodev_Payment_Gateway {

		/** @var array */
		public $settings = [];

		/** @param array $settings the saved settings. */
		public function __construct( array $settings ) {
			$this->settings = $settings;
		}

		/** @return bool */
		public function inherit_settings() {
			return false;
		}

		/** @return string */
		public function get_payment_type() {
			return self::PAYMENT_TYPE_LOANS;
		}

		/** @return array */
		protected function get_method_form_fields(): array {
			return [];
		}
	}

	/**
	 * @covers \Woodev_Payment_Gateway::load_settings
	 */
	final class PaymentGatewayLoadSettingsDynamicPropertyTest extends TestCase {

		/** @return void */
		public function test_loading_the_delivery_on_receipt_settings_raises_no_deprecation(): void {
			$deprecations = [];

			set_error_handler(
				static function ( $errno, $errstr ) use ( &$deprecations ) {
					$deprecations[] = $errstr;

					return true;
				},
				E_DEPRECATED
			);

			try {
				$gateway = new Woodev_Test_Gateway_For_Load_Settings(
					[
						'delivery_on_receipt'        => 'yes',
						'delivery_on_receipt_notice' => 'Pay on receipt',
						'connection_settings'        => '',
						'filter_added_field'         => 'x',
					]
				);
				$gateway->load_settings();
			} finally {
				restore_error_handler();
			}

			$this->assertSame( [], $deprecations );
			$this->assertSame( 'yes', $gateway->delivery_on_receipt );
			$this->assertSame( 'Pay on receipt', $gateway->delivery_on_receipt_notice );
		}
	}
}
