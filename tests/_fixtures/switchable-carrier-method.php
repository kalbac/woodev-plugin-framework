<?php
/**
 * The fixture pickup carrier with a switch: while «down», its rate request throws (#2121).
 *
 * Required from `RateFailureRecoveryCheckoutTest`: the parent class exists only once the fixture plugin has booted.
 *
 * @package Woodev\Tests\Fixtures
 */

defined( 'ABSPATH' ) || exit;

use Woodev\Framework\Shipping\Shipping_Rate;

/**
 * @since 2.1.32
 */
final class Woodev_Switchable_Carrier_Method extends Woodev_Test_Shipping_Method {

	/** @var bool whether the carrier fails */
	public static bool $down = false;

	/** @var string|null the only parcel (`woodev_test_parcel`) it fails for; `null` for every package */
	public static ?string $down_for = null;

	/** @var int how many times the carrier was asked */
	public static int $calls = 0;

	/**
	 * @param array                      $package the package.
	 * @param \Woodev_Packer_Result|null $packed  the packed result.
	 * @return Shipping_Rate|null
	 *
	 * @throws \Woodev_API_Exception while the carrier is down.
	 */
	protected function rate_package( array $package, ?\Woodev_Packer_Result $packed ): ?Shipping_Rate {
		++self::$calls;

		if ( self::$down && ( null === self::$down_for || ( $package['woodev_test_parcel'] ?? null ) === self::$down_for ) ) {
			throw new \Woodev_API_Exception( 'cURL error 28: Operation timed out' );
		}

		return parent::rate_package( $package, $packed );
	}
}
