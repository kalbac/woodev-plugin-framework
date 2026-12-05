<?php
/**
 * A buyer who pays in another currency (#2183): the package carries the buyer's amounts, while the method's
 * thresholds, limits and the carrier's price are in the shop currency.
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit\Shipping;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\{Order_Amount, Shipping_Method, Shipping_Rate, Shop_Currency};
use Woodev\Tests\Unit\TestCase;

// the price-features probe (and through it the `WC_Shipping_Method` stub) lives there
require_once __DIR__ . '/PriceFeaturesTest.php';

require_once dirname( __DIR__, 3 ) . '/woodev/shipping-method/class-shop-currency.php';

/**
 * The probe: remembers the package the carrier was asked to price.
 */
class Woodev_Test_Shop_Currency_Method extends Woodev_Test_Price_Features_Method {

	/**
	 * The package `rate_package()` received.
	 *
	 * @var array
	 */
	public array $rated_package = [];

	/**
	 * Remembers the package.
	 *
	 * @param array                      $package package.
	 * @param \Woodev_Packer_Result|null $packed  parcels.
	 * @return Shipping_Rate|null
	 */
	protected function rate_package( array $package, ?\Woodev_Packer_Result $packed ): ?Shipping_Rate {
		$this->rated_package = $package;

		return parent::rate_package( $package, $packed );
	}
}

/**
 * @coversDefaultClass \Woodev\Framework\Shipping\Shop_Currency
 */
final class ShopCurrencyTest extends TestCase {

	/**
	 * The currency the buyer pays in.
	 *
	 * @var string
	 */
	private string $active_currency = 'RUB';

	/**
	 * The rate of the active currency per one unit of the shop currency; `null` for a shop without FOX.
	 *
	 * @var float|null
	 */
	private ?float $fox_rate = null;

	/**
	 * What a site's own `woodev_shipping_amount_in_shop_currency` callback does; `null` for none.
	 *
	 * @var callable|null
	 */
	private $site_converter = null;

	/**
	 * Stubs a rouble shop whose active currency and converters the test chooses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->active_currency = 'RUB';
		$this->fox_rate        = null;
		$this->site_converter  = null;

		Order_Amount::reset();
		Order_Amount::use_runtime_for_tests( null, 2 );

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'woocommerce_currency' === $name ? 'RUB' : $fallback );
		Functions\when( 'get_woocommerce_currency' )->alias( fn() => $this->active_currency );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wc_get_weight' )->returnArg( 1 );
		Functions\when( 'wc_get_dimension' )->returnArg( 1 );
		Functions\when( 'wc_coupons_enabled' )->justReturn( true );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults = [] ) => array_merge( (array) $defaults, (array) $args ) );
		Functions\when( 'apply_filters' )->alias( fn( $tag, $value = null, ...$args ) => $this->filter( $tag, $value, ...$args ) );
	}

	/**
	 * Forgets the cart stand-in.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Order_Amount::reset();

		parent::tearDown();
	}

	/**
	 * The two converters, as FOX and a site's own code would answer.
	 *
	 * @param string $tag     filter name.
	 * @param mixed  $value   filtered value.
	 * @param mixed  ...$args the other arguments.
	 * @return mixed
	 */
	private function filter( string $tag, $value, ...$args ) {

		if ( 'woocs_back_convert_price' === $tag && null !== $this->fox_rate ) {
			$this->assertSame( [ true ], $args, 'FOX is asked to leave amounts alone while it only displays currencies' );

			// FOX answers a formatted string
			return number_format( $value / $this->fox_rate, 2, '.', '' );
		}

		if ( 'woodev_shipping_amount_in_shop_currency' === $tag && null !== $this->site_converter ) {
			return ( $this->site_converter )( $value, ...$args );
		}

		return $value;
	}

	/**
	 * Switches the buyer to a currency FOX converts.
	 *
	 * @param string $currency currency code.
	 * @param float  $rate     units of it per rouble.
	 * @return void
	 */
	private function pay_in( string $currency, float $rate ): void {
		$this->active_currency = $currency;
		$this->hook_fox( $rate );
	}

	/**
	 * FOX is on the site: its back-conversion filter is hooked.
	 *
	 * @param float $rate units of the active currency per rouble.
	 * @return void
	 */
	private function hook_fox( float $rate ): void {
		$this->fox_rate = $rate;

		add_filter( 'woocs_back_convert_price', '__return_zero' );
	}

	/**
	 * A site hooks the framework's own conversion filter.
	 *
	 * @param callable $converter what the callback answers.
	 * @return void
	 */
	private function hook_site_converter( callable $converter ): void {
		$this->site_converter = $converter;

		add_filter( 'woodev_shipping_amount_in_shop_currency', '__return_zero' );
	}

	/**
	 * A probe with the features and settings given, whose carrier asks 100 roubles.
	 *
	 * @param string[]             $features declared features.
	 * @param array<string, mixed> $options  saved instance options.
	 * @return Woodev_Test_Shop_Currency_Method
	 */
	private function method( array $features, array $options = [] ): Woodev_Test_Shop_Currency_Method {
		$method                = new Woodev_Test_Shop_Currency_Method();
		$method->supports      = $features;
		$method->option_values = $options;
		$method->next_rate     = new Shipping_Rate( 'cost-limits', 'cost-limits:1', 'Courier', 100 );

		return $method;
	}

	/**
	 * A one-line package worth `$amount` in the active currency.
	 *
	 * @param float $amount goods value.
	 * @return array
	 */
	private function package( float $amount ): array {
		return [
			'contents'      => [
				'line' => [
					'quantity'   => 1,
					'line_total' => $amount,
				],
			],
			'contents_cost' => $amount,
			'cart_subtotal' => $amount,
		];
	}

	/**
	 * The cost WooCommerce is handed, `null` when the method offers none.
	 *
	 * @param Woodev_Test_Shop_Currency_Method $method  probe.
	 * @param array                            $package package.
	 * @return float|null
	 */
	private function cost( Woodev_Test_Shop_Currency_Method $method, array $package ): ?float {
		$method->calculate_shipping( $package );

		return [] === $method->added_rates ? null : (float) $method->added_rates[0]['cost'];
	}

	/**
	 * The cases measured on the rig: a 1000 rouble cart against a rouble threshold.
	 *
	 * @return array<string, array{0: string, 1: float, 2: float, 3: string, 4: float}>
	 */
	public function thresholds(): array {
		return [
			'USD cart above the threshold is free' => [ 'USD', 0.0125, 12.5, '500', 0.0 ],
			'KZT cart below the threshold is paid' => [ 'KZT', 5.5, 5500.0, '2000', 100.0 ],
		];
	}

	/**
	 * @dataProvider thresholds
	 *
	 * @param string $currency  the buyer's currency.
	 * @param float  $rate      its rate.
	 * @param float  $amount    the cart in it.
	 * @param string $threshold the threshold in roubles.
	 * @param float  $expected  the delivery cost in roubles.
	 * @return void
	 */
	public function test_the_free_shipping_threshold_is_compared_in_the_shop_currency( string $currency, float $rate, float $amount, string $threshold, float $expected ): void {
		$this->pay_in( $currency, $rate );

		$method = $this->method( [ Shipping_Method::FEATURE_FREE_SHIPPING ], [ 'free_cost' => $threshold ] );

		$this->assertSame( $expected, $this->cost( $method, $this->package( $amount ) ) );
	}

	/**
	 * @return void
	 */
	public function test_a_percentage_markup_is_taken_from_the_amount_in_the_shop_currency(): void {
		$this->pay_in( 'USD', 0.0125 );

		$method = $this->method( [ Shipping_Method::FEATURE_MARKUP, Shipping_Method::FEATURE_SHOP_CURRENCY ], [ 'fee' => '10%' ] );

		$this->assertSame( 200.0, $this->cost( $method, $this->package( 12.5 ) ) );
	}

	/**
	 * @return void
	 */
	public function test_the_order_amount_limits_are_compared_in_the_shop_currency(): void {
		$this->pay_in( 'KZT', 5.5 );

		$method = $this->method( [ Shipping_Method::FEATURE_ORDER_AMOUNT_LIMITS ], [ 'max_order_cost' => '1500' ] );

		$this->assertSame( 100.0, $this->cost( $method, $this->package( 5500 ) ) );
	}

	/**
	 * @return void
	 */
	public function test_a_carrier_that_opted_in_reads_the_whole_package_in_the_shop_currency(): void {
		$this->pay_in( 'USD', 0.0125 );

		$method  = $this->method( [ Shipping_Method::FEATURE_SHOP_CURRENCY ] );
		$package = $this->package( 12.5 );

		$package['contents']['line']['line_subtotal'] = '25';
		$package['contents']['line']['line_tax']      = 2.5;
		$package[ Order_Amount::PACKAGE_KEY ]         = '10';

		$this->cost( $method, $package );

		$this->assertSame( 1000.0, $method->rated_package['contents_cost'] );
		$this->assertSame( 1000.0, $method->rated_package['cart_subtotal'] );
		$this->assertSame( 800.0, $method->rated_package[ Order_Amount::PACKAGE_KEY ] );
		$this->assertSame(
			[
				'quantity'      => 1,
				'line_total'    => 1000.0,
				'line_subtotal' => 2000.0,
				'line_tax'      => 200.0,
			],
			$method->rated_package['contents']['line']
		);
	}

	/**
	 * A method written before the opt-in may quote in the buyer's currency, also under a newer framework copy
	 * another plugin brought: its package and its markup base stay as they were, while the threshold is still
	 * measured in the shop currency.
	 *
	 * @return void
	 */
	public function test_a_carrier_that_did_not_opt_in_keeps_the_buyers_package(): void {
		$this->pay_in( 'USD', 0.0125 );

		$method  = $this->method( [ Shipping_Method::FEATURE_MARKUP, Shipping_Method::FEATURE_FREE_SHIPPING ], [ 'fee' => '10%', 'free_cost' => '2000' ] );
		$package = $this->package( 12.5 );

		$this->assertSame( 101.25, $this->cost( $method, $package ) );
		$this->assertSame( $package, $method->rated_package );
	}

	/**
	 * @return void
	 */
	public function test_a_site_can_convert_for_a_plugin_the_framework_does_not_know(): void {
		$this->active_currency = 'USD';
		$this->hook_site_converter( static fn( $converted, $buyer_amount ) => $buyer_amount * 80 );

		$this->assertSame( 1000.0, Shop_Currency::package( [ 'contents_cost' => 12.5 ] )['contents_cost'] );
	}

	/**
	 * @return void
	 */
	public function test_an_answer_that_is_not_a_number_is_discarded(): void {
		$this->pay_in( 'USD', 0.0125 );
		$this->hook_site_converter( static fn() => 'n/a' );

		$this->assertSame( 1000.0, Shop_Currency::package( [ 'contents_cost' => 12.5 ] )['contents_cost'] );
	}

	/**
	 * @return void
	 */
	public function test_without_a_converting_plugin_the_amounts_stay(): void {
		$this->active_currency = 'USD';

		$this->assertSame( 12.5, Shop_Currency::package( [ 'contents_cost' => 12.5 ] )['contents_cost'] );
	}

	/**
	 * A shop-currency package is not even offered to the converters, so their rounding cannot move it.
	 *
	 * @return void
	 */
	public function test_a_package_in_the_shop_currency_is_left_alone(): void {
		$this->hook_fox( 2.0 );
		$this->hook_site_converter( static fn() => 0.0 );

		$package = $this->package( 99.999 );

		$this->assertSame( $package, Shop_Currency::package( $package ) );
	}

	/**
	 * Keeps what is written to transients, so a second quote can hit the first one's rate.
	 *
	 * @return void
	 */
	private function keep_transients(): void {
		$transients = [];

		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( &$transients ) {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transients ): bool {
				$transients[ $key ] = $value;

				return true;
			}
		);
	}

	/**
	 * A release that switches the opt-in on (or a rollback that switches it off) prices another package: the rate
	 * cached in the old mode must not answer. The markup is 10% of 12.50 off and of 1000 on.
	 *
	 * @return array<string, array{0: bool, 1: float, 2: float}>
	 */
	public function mode_switches(): array {
		return [
			'the method opts in'  => [ false, 101.25, 200.0 ],
			'the method opts out' => [ true, 200.0, 101.25 ],
		];
	}

	/**
	 * @dataProvider mode_switches
	 *
	 * @param bool  $opted_in_first whether the first quote is made with the opt-in.
	 * @param float $before         its cost.
	 * @param float $after          the cost after the switch.
	 * @return void
	 */
	public function test_a_cached_rate_does_not_survive_a_switched_opt_in( bool $opted_in_first, float $before, float $after ): void {
		$this->keep_transients();
		$this->pay_in( 'USD', 0.0125 );

		$quote = function ( bool $opted_in ): float {
			$features = [ Shipping_Method::FEATURE_MARKUP, Shipping_Method::FEATURE_RATE_CACHE ];

			if ( $opted_in ) {
				$features[] = Shipping_Method::FEATURE_SHOP_CURRENCY;
			}

			return (float) $this->cost( $this->method( $features, [ 'fee' => '10%' ] ), $this->package( 12.5 ) );
		};

		$this->assertSame( $before, $quote( $opted_in_first ) );
		$this->assertSame( $after, $quote( ! $opted_in_first ) );
	}

	/**
	 * The conversion moves while the buyer's package and currency stay the same.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function converters(): array {
		return [
			'FOX changes its rate'            => [ 'fox' ],
			'a site converter changes answer' => [ 'site' ],
		];
	}

	/**
	 * At 80 roubles a dollar the 12.50 cart is 1000 and pays; at 100 it is 1250 and ships free. A rate cached
	 * for the first conversion must not answer for the second, while an unchanged conversion still hits the cache.
	 *
	 * @dataProvider converters
	 *
	 * @param string $converter which converter is hooked.
	 * @return void
	 */
	public function test_a_cached_rate_does_not_survive_a_changed_conversion( string $converter ): void {
		$this->keep_transients();

		$this->active_currency = 'USD';

		$convert_at = function ( float $roubles ) use ( $converter ): void {
			if ( 'fox' === $converter ) {
				$this->hook_fox( 1 / $roubles );
			} else {
				$this->hook_site_converter( static fn( $converted, $buyer_amount ) => $buyer_amount * $roubles );
			}
		};
		$quote      = function (): array {
			$method = $this->method( [ Shipping_Method::FEATURE_FREE_SHIPPING, Shipping_Method::FEATURE_RATE_CACHE ], [ 'free_cost' => '1100' ] );

			return [ $this->cost( $method, $this->package( 12.5 ) ), [] !== $method->rated_package ];
		};

		$convert_at( 80 );

		$this->assertSame( [ 100.0, true ], $quote() );
		$this->assertSame( [ 100.0, false ], $quote(), 'the same conversion is served from the cache' );

		$convert_at( 100 );

		$this->assertSame( [ 0.0, true ], $quote() );
	}

	/**
	 * A shop-currency buyer keeps the key an installed site already has.
	 *
	 * @return void
	 */
	public function test_only_a_converted_package_adds_to_the_rate_cache_key(): void {
		$method = $this->method( [ Shipping_Method::FEATURE_RATE_CACHE ] );

		$this->hook_fox( 0.0125 );

		$this->assertArrayNotHasKey( 'shop_amounts', $method->get_rate_cache_context( $this->package( 1000 ) ) );

		$this->active_currency = 'USD';

		$this->assertSame(
			[
				'package' => [
					'contents_cost' => 1000.0,
					'cart_subtotal' => 1000.0,
				],
				'lines'   => [ 'line' => [ 'line_total' => 1000.0 ] ],
			],
			$method->get_rate_cache_context( $this->package( 12.5 ) )['shop_amounts']
		);
	}

	/**
	 * The admin order wizard prices an order's lines; the currency of the manager's own request says nothing
	 * about them.
	 *
	 * @return void
	 */
	public function test_the_admin_order_wizard_package_is_not_converted(): void {
		$this->pay_in( 'USD', 0.0125 );

		$method = $this->method( [ Shipping_Method::FEATURE_SHOP_CURRENCY ] );
		$flag   = new \ReflectionProperty( Shipping_Method::class, 'admin_rate_calculation' );

		// PHP 8.1 opened every property to reflection and 8.5 deprecates the call
		if ( PHP_VERSION_ID < 80100 ) {
			$flag->setAccessible( true );
		}

		$flag->setValue( $method, true );

		$this->cost( $method, $this->package( 1000 ) );

		$this->assertSame( 1000.0, $method->rated_package['contents_cost'] );
	}
}
