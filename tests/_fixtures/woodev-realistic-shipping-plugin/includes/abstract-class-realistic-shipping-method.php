<?php
/**
 * Realistic shipping fixture method base.
 *
 * @package Woodev_Realistic_Shipping_Fixture
 */

defined( 'ABSPATH' ) || exit;

use Woodev\Framework\Shipping\{Shipping_Method, Shipping_Plugin, Shipping_Rate};

/**
 * Shared fixture method base mirroring production shipping plugins with method subclasses.
 */
abstract class Abstract_Woodev_Realistic_Shipping_Method extends Shipping_Method {

	/**
	 * Gets the fixture plugin instance.
	 *
	 * @return Shipping_Plugin
	 */
	protected function get_plugin(): Shipping_Plugin {
		return woodev_realistic_shipping_plugin();
	}

	/**
	 * Gets fixture settings fields.
	 *
	 * @return array<string,mixed>
	 */
	protected function get_method_form_fields(): array {
		return [];
	}

	/**
	 * Calculates a deterministic fixture rate.
	 *
	 * @param array<string,mixed>        $package Shipping package.
	 * @param \Woodev_Packer_Result|null $packed  Packed parcels, or null.
	 * @return Shipping_Rate|null
	 */
	protected function rate_package( array $package, ?\Woodev_Packer_Result $packed ): ?Shipping_Rate {
		return new Shipping_Rate(
			$this->id,
			$this->get_rate_id(),
			$this->method_title,
			// a delivery that is collected on receipt has to cost something: a free rate is left alone (#1475)
			static::declares_delivery_on_receipt() ? '350' : '0',
			null,
			[ 'carrier_boxes' => \Woodev\Framework\Shipping\Packaging::get_carrier_boxes( $packed ) ]
		);
	}

	/**
	 * The rig lever for «доставка при получении» (#1475): off by default, so the fixture behaves as it always did.
	 * `wp option update woodev_test_delivery_on_receipt yes` makes both realistic methods carriers that collect their
	 * price on receipt (and gives them a price to collect), and gives `woodev_test_gateway` the gateway feature —
	 * docs-internal/wiki/local-rig.md.
	 *
	 * @return bool
	 */
	public static function declares_delivery_on_receipt(): bool {
		return 'yes' === get_option( 'woodev_test_delivery_on_receipt', 'no' );
	}
}
