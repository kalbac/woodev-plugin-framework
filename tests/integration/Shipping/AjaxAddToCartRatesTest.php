<?php
/**
 * Integration: a cart changed through `admin-ajax.php` keeps its carrier rates, against REAL WooCommerce (#2229).
 *
 * Themes add to the cart through `admin-ajax.php`, where `is_admin()` is true. The cart is loaded from the
 * session there, the totals are recalculated, and whatever the carrier methods answer is kept in the session
 * under the package hash — so a veto on that request hid every carrier rate until the cart changed again.
 *
 * @package Woodev\Tests\Integration\Shipping
 */

namespace Woodev\Tests\Integration\Shipping;

use Woodev\Tests\Integration\TestCase;

/**
 * @covers \Woodev\Framework\Shipping\Shipping_Method::calculate_shipping
 */
class AjaxAddToCartRatesTest extends TestCase {

	/** @var \WC_Shipping_Zone */
	private \WC_Shipping_Zone $zone;

	/** @var string the fixture carrier's rate id. */
	private string $carrier_rate = '';

	/** @var \WC_Product_Simple */
	private \WC_Product_Simple $product;

	/** @var mixed the screen before the test. */
	private $original_screen;

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->original_screen = $GLOBALS['current_screen'] ?? null;

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		update_option( 'woocommerce_ship_to_countries', '' );

		$this->zone = new \WC_Shipping_Zone();
		$this->zone->set_zone_name( 'AJAX add-to-cart zone' );
		$this->zone->add_location( 'RU', 'country' );
		$this->zone->save();

		$this->carrier_rate = \Woodev_Test_Shipping_Method::METHOD_ID . ':' . $this->zone->add_shipping_method( \Woodev_Test_Shipping_Method::METHOD_ID );

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->load_shipping_methods();

		$this->product = new \WC_Product_Simple();
		$this->product->set_name( 'Parcel' );
		$this->product->set_regular_price( '100' );
		$this->product->save();

		WC()->cart->empty_cart();
		WC()->customer->set_shipping_country( 'RU' );
		WC()->customer->set_shipping_city( 'Омск' );
		WC()->customer->set_shipping_postcode( '644000' );
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'wp_doing_ajax', '__return_true' );

		if ( null === $this->original_screen ) {
			unset( $GLOBALS['current_screen'] );
		} else {
			$GLOBALS['current_screen'] = $this->original_screen;
		}

		WC()->cart->empty_cart();
		WC()->session->set( 'shipping_for_package_0', null );
		WC()->session->set( 'chosen_shipping_methods', null );
		$this->zone->delete( true );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		parent::tearDown();
	}

	/**
	 * @return void
	 */
	public function test_an_add_to_cart_through_admin_ajax_gets_the_carrier_rate(): void {

		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertContains( $this->carrier_rate, $this->add_to_loaded_cart() );
	}

	/**
	 * The guard keeps its purpose: a wp-admin screen asks the carrier nothing.
	 *
	 * @return void
	 */
	public function test_a_wp_admin_screen_gets_no_carrier_rate(): void {

		set_current_screen( 'dashboard' );

		$this->assertNotContains( $this->carrier_rate, $this->add_to_loaded_cart() );
	}

	/**
	 * Loads the cart from the session, as a request does, then adds the product.
	 *
	 * @return string[] the rate ids of the first package.
	 */
	private function add_to_loaded_cart(): array {

		WC()->cart->get_cart_from_session();

		$this->assertTrue( is_admin(), 'precondition: the request reads as admin' );
		$this->assertGreaterThan( 0, did_action( 'woocommerce_cart_loaded_from_session' ) );

		WC()->cart->add_to_cart( $this->product->get_id() );
		WC()->cart->calculate_totals();

		$packages = WC()->shipping()->get_packages();

		$this->assertNotEmpty( $packages, 'precondition: the cart ships' );

		return array_keys( $packages[0]['rates'] );
	}
}
