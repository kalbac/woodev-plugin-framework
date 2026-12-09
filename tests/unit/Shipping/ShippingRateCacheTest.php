<?php
/**
 * Shipping_Rate_Cache — the transient-backed cache of successful rates (#958, spec §6 / SP-6).
 *
 * @package Woodev\Tests\Unit
 */

namespace {

	if ( ! class_exists( 'WC_Cache_Helper', false ) ) {
		/** Shipping cache generation double. */
		class WC_Cache_Helper {
			public static function get_transient_version( string $group ): string {
				return 'shipping-generation-1';
			}
		}
	}

	if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
		class WC_Payment_Gateway {}
	}

	if ( ! class_exists( 'WC_Shipping_Method', false ) ) {
		/**
		 * Minimal WooCommerce shipping method base — identical to the stub in
		 * `ShippingMethodFilterReturnGuardsTest`; whichever file loads first wins, so the two must match.
		 */
		class WC_Shipping_Method {

			/** @var string */
			public $id;

			/** @var array */
			public array $supports = [];

			/** @var array */
			public $instance_form_fields = [];

			/** @var array */
			public $settings = [];

			/** @var string */
			public $title = '';

			/**
			 * @param string $feature feature flag.
			 * @return bool
			 */
			public function supports( $feature ) {
				return in_array( $feature, $this->supports, true );
			}

			/**
			 * @param string $key     option key.
			 * @param mixed  $default fallback.
			 * @return mixed
			 */
			public function get_option( $key, $default = null ) {
				return $this->settings[ $key ] ?? $default;
			}

			/** @return string */
			public function get_title() {
				return $this->instance_title;
			}
		}
	}
}

namespace Woodev\Tests\Unit\Shipping {

	use Brain\Monkey\Functions;
	use Mockery;
	use Woodev\Framework\Shipping\Location\Location_Record;
	use Woodev\Framework\Shipping\Location\Location_Service;
	use Woodev\Framework\Shipping\Order_Amount;
	use Woodev\Framework\Shipping\Shipping_Method;
	use Woodev\Framework\Shipping\Shipping_Plugin;
	use Woodev\Framework\Shipping\Shipping_Rate;
	use Woodev\Framework\Shipping\Shipping_Rate_Cache;
	use Woodev\Tests\Unit\TestCase;

	/** WooCommerce session double used across successive checkout requests. */
	class Hidden_Reason_Test_Session {
		public array $data = [];
		public int $writes = 0;

		public function get( string $key, $default = null ) {
			return $this->data[ $key ] ?? $default;
		}

		public function set( string $key, $value ): void {
			++$this->writes;
			$this->data[ $key ] = $value;
		}
	}

	/** Current calculated packages, which WC populates even on session cache hits. */
	class Hidden_Reason_Test_WooCommerce {
		public Hidden_Reason_Test_Session $session;
		public array $packages = [];

		public function __construct() {
			$this->session = new Hidden_Reason_Test_Session();
		}

		public function shipping(): self {
			return $this;
		}

		public function get_packages(): array {
			return $this->packages;
		}
	}

	/** Minimal Shipping_Plugin double (the real constructor is bypassed). */
	class Woodev_Test_Shipping_Plugin_For_Rate_Cache extends Shipping_Plugin {

		/** @var \Woodev\Framework\Shipping\Pickup\Pickup_Handler|null */
		public $pickup_handler = null;

		/** @var Location_Service|null the location layer of the plugin; null = reading it fails */
		public $location_service_double = null;

		/** @var int the store product id the licence gate (#1270) sees; 0 = no store product, never gated */
		public int $download_id = 0;

		/** @var \Woodev_Plugins_License|null the licence engine the gate asks when there IS a store product */
		public $license = null;

		/** @var string the plugin id — two probes with different ids are two carrier plugins on one checkout. */
		public string $plugin_id = 'rate-cache';

		/** @var array<string, bool> «Логирование» (`enable_debug`) by plugin id; a plugin that is not listed has it off. */
		public static array $debug = [];

		/** @var string[] what the plugins wrote to the log at the error level (always written, whatever the debug mode). */
		public static array $errors = [];

		/**
		 * What the plugins wrote to the log at the debug level.
		 *
		 * @var string[]
		 */
		public static array $debug_lines = [];

		public function __construct() {}

		/** @return bool */
		public function is_debug_enabled(): bool {
			return self::$debug[ $this->plugin_id ] ?? false;
		}

		/** @return \Woodev_Plugins_License|null */
		public function get_license_instance() {
			return $this->license;
		}

		/** @return \Woodev\Framework\Shipping\Pickup\Pickup_Handler|null */
		public function get_pickup_handler(): ?\Woodev\Framework\Shipping\Pickup\Pickup_Handler {
			return $this->pickup_handler;
		}

		/**
		 * The injected location layer.
		 *
		 * @return Location_Service
		 * @throws \RuntimeException When the test gave the plugin none.
		 */
		public function get_location_service(): Location_Service {
			if ( null === $this->location_service_double ) {
				throw new \RuntimeException( 'no location layer' );
			}

			return $this->location_service_double;
		}

		/** @return array */
		protected function get_shipping_method_classes(): array {
			return [];
		}

		/** @return string */
		protected function get_file() {
			return __FILE__;
		}

		/** @return string */
		public function get_plugin_name() {
			return 'Rate Cache Plugin';
		}

		/** @return int */
		public function get_download_id() {
			return $this->download_id;
		}

		/** @return string */
		public function get_id() {
			return $this->plugin_id;
		}

		/** @return string */
		public function get_id_underscored() {
			return 'rate_cache';
		}

		/** @return null */
		public function get_api(): ?\Woodev\Framework\Shipping\Api\Shipping_API {
			return null;
		}

		/**
		 * @param string      $message log line.
		 * @param string|null $log_id  log id.
		 * @return void
		 */
		public function log( $message, $log_id = null ) {}

		/**
		 * @param string      $message log line.
		 * @param string|null $log_id  log id.
		 * @return void
		 */
		public function log_error( $message, $log_id = null ): void {
			self::$errors[] = (string) $message;
		}

		/**
		 * Collects the debug line instead of writing it to the WooCommerce logger.
		 *
		 * @param string      $message log line.
		 * @param string|null $log_id  log id.
		 * @return void
		 */
		public function log_debug( $message, $log_id = null ): void {
			self::$debug_lines[] = (string) $message;
		}
	}

	/** Minimal Shipping_Method double that counts carrier calls. */
	class Woodev_Test_Shipping_Method_For_Rate_Cache extends Shipping_Method {

		/** @var string */
		public $id = 'rate-cache-method';

		/** @var int */
		public $instance_id = 1;

		/** @var array */
		public $instance_settings = [];

		/** @var array opted in by default: the cache is OFF for a method that does not declare the feature. */
		public array $supports = [ Shipping_Method::FEATURE_RATE_CACHE ];

		/** @var string courier unless a test makes the probe a pickup method. */
		public string $delivery_type = Shipping_Method::TYPE_COURIER;

		/** @var array */
		public $instance_form_fields = [];

		/** @var array options returned by get_option() — kept apart from instance_settings so a test can move one without the other. */
		public array $option_values = [];

		/** @var string payment method the probe pretends is chosen. */
		public string $payment = '';

		/** @var array<string, mixed> what the calculation writes into `instance_settings`, as `WC_Shipping_Method::get_instance_option()` does on a first read. */
		public array $settings_writes = [];

		/** @var \Woodev\Framework\Shipping\Pickup\Pickup_Handler|null */
		public $pickup_handler = null;

		/** @var Location_Service|null the location layer of that plugin */
		public $location_service = null;

		/** @var int store product id of the plugin this probe sits in (#1270); 0 = never gated */
		public int $download_id = 0;

		/** @var \Woodev_Plugins_License|null the licence engine of that plugin */
		public $license = null;

		/** @var Shipping_Rate|null */
		public ?Shipping_Rate $next_rate = null;

		/** @var \Throwable|null */
		public ?\Throwable $next_exception = null;

		/** @var int */
		public int $carrier_calls = 0;

		/** @var int */
		public int $added = 0;

		/** @var bool whether this probe reports a carrier reason before returning. */
		public bool $report_hidden = false;

		/** @var string the instance title the shop gave this probe (what the buyer sees). */
		public string $instance_title = 'Rate Cache Method';

		/** @var string the reason text this probe reports — the plugin's text, never the title. */
		public string $reason_text = 'No service in this area.';

		/** @var string id of the plugin this probe sits in. */
		public string $plugin_id = 'rate-cache';

		public function __construct() {}

		/**
		 * @param array $args rate args.
		 * @return void
		 */
		public function add_rate( $args = [] ) {
			++$this->added;
		}

		/** @return string */
		public function get_title() {
			return $this->instance_title;
		}

		/** @return array the instance fields, as WooCommerce answers them. */
		public function get_instance_form_fields() {
			return $this->instance_form_fields;
		}

		/** @return string the option the instance settings are saved under, as WooCommerce names it. */
		public function get_instance_option_key() {
			return 'woocommerce_' . $this->id . '_' . $this->instance_id . '_settings';
		}

		/** @return string */
		public static function get_method_id(): string {
			return 'rate-cache-method';
		}

		/** @return string */
		public function get_delivery_type(): string {
			return $this->delivery_type;
		}

		/** @return array */
		protected function get_method_form_fields(): array {
			return [];
		}

		/**
		 * @param string $key           option key.
		 * @param mixed  $empty_value   fallback.
		 * @return mixed
		 */
		public function get_option( $key, $empty_value = null ) {
			return $this->option_values[ $key ] ?? $empty_value;
		}

		/** @return string */
		protected function chosen_payment_method(): string {
			return $this->payment;
		}

		/** @return Shipping_Plugin */
		protected function get_plugin(): Shipping_Plugin {
			$plugin                 = new Woodev_Test_Shipping_Plugin_For_Rate_Cache();
			$plugin->pickup_handler = $this->pickup_handler;

			$plugin->location_service_double = $this->location_service;
			$plugin->download_id    = $this->download_id;
			$plugin->license        = $this->license;
			$plugin->plugin_id      = $this->plugin_id;

			return $plugin;
		}

		/**
		 * @param array                      $package unused.
		 * @param \Woodev_Packer_Result|null $packed  unused.
		 * @return Shipping_Rate|null
		 */
		protected function rate_package( array $package, ?\Woodev_Packer_Result $packed ): ?Shipping_Rate {
			++$this->carrier_calls;
			$this->instance_settings = array_merge( $this->instance_settings, $this->settings_writes );

			if ( $this->report_hidden ) {
				$this->report_hidden( 'no_service', $this->reason_text, [ 'diagnostic' => 'request only' ] );
			}

			if ( null !== $this->next_exception ) {
				throw $this->next_exception;
			}

			return $this->next_rate;
		}
	}

	/** A carrier that adds a global setting (its origin / account) through the context seam. */
	class Woodev_Test_Shipping_Method_With_Origin extends Woodev_Test_Shipping_Method_For_Rate_Cache {

		/** @var mixed read from a «global plugin setting». */
		public $origin = 'MOW';

		/**
		 * @param array $package package.
		 * @return array
		 */
		public function get_rate_cache_context( array $package ): array {
			$context           = parent::get_rate_cache_context( $package );
			$context['origin'] = $this->origin;

			return $context;
		}
	}

	/**
	 * @coversDefaultClass \Woodev\Framework\Shipping\Shipping_Rate_Cache
	 */
	final class ShippingRateCacheTest extends TestCase {

		/** @var array<string, mixed> in-memory transients. */
		private array $store = [];

		/** @var int[] TTLs handed to set_transient(). */
		private array $ttls = [];

		/** @var array<string, callable> filter overrides by tag. */
		private array $filters = [];

		/** @var string */
		private string $currency = 'RUB';

		/** @var int get/set_transient calls — a method that did not opt in must leave this at zero. */
		private int $transient_calls = 0;

		/** @var bool current user's manager capability in checkout renderer tests. */
		private bool $can_manage_woocommerce = false;

		/** @var array<string, mixed> Store API endpoint definitions captured in tests. */
		private array $endpoint_definitions = [];

		/** @var array<string, mixed> WooCommerce options by name. */
		private array $options = [];

		/** @return void */
		protected function setUp(): void {
			parent::setUp();

			// the default-dimensions handler converts its built-in defaults (#955): units are not under test here
			Functions\when( 'wc_get_weight' )->returnArg( 1 );
			Functions\when( 'wc_get_dimension' )->returnArg( 1 );

			// the order amount is read at the shop's price decimals (#1722); WooCommerce is not here to ask
			Order_Amount::use_runtime_for_tests( null, 2 );

			$this->store    = [];
			$this->ttls     = [];
			$this->filters  = [];
			$this->currency = 'RUB';

			$this->transient_calls = 0;
			$this->options         = [];
			$this->can_manage_woocommerce = false;
			$this->endpoint_definitions = [];
			// the Store API payload registers once per process; each test captures its own definition
			$registered = new \ReflectionProperty( \Woodev\Framework\Shipping\Checkout\Checkout_Handler::class, 'hidden_reason_endpoint_registered' );
			if ( PHP_VERSION_ID < 80100 ) {
				$registered->setAccessible( true );
			}
			$registered->setValue( null, false );
			$GLOBALS['woocommerce'] = new Hidden_Reason_Test_WooCommerce();
			$this->reset_hidden_reasons();
			$this->reset_hidden_reason_plugins();
			// the plugin's «Логирование» is ON unless a test says otherwise (#68); each test starts with no log lines
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug  = [ 'rate-cache' => true ];
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$errors = [];
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug_lines = [];
			$this->reset_logged_hidden_reasons();

			Functions\when( 'get_transient' )->alias(
				function ( $key ) {
					++$this->transient_calls;

					return $this->store[ $key ] ?? false;
				}
			);
			Functions\when( 'set_transient' )->alias(
				function ( $key, $value, $ttl = 0 ) {
					++$this->transient_calls;

					$this->store[ $key ] = $value;
					$this->ttls[]        = $ttl;

					return true;
				}
			);
			Functions\when( 'get_woocommerce_currency' )->alias( fn() => $this->currency );
			Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
			// the store's boxes (#1138) strip tags from a box's name
			Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
			Functions\when( 'is_admin' )->justReturn( false );
			Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
			Functions\when( 'wp_unslash' )->returnArg( 1 );
			// the effective package values read the store's default dimensions (#955), a settings handler
			Functions\when( 'wp_parse_args' )->alias(
				static function ( $args, $defaults = [] ) {
					return array_merge( (array) $defaults, (array) $args );
				}
			);
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			Functions\when( 'apply_filters' )->alias(
				function ( $tag, $value = null, ...$args ) {
					return isset( $this->filters[ $tag ] ) ? ( $this->filters[ $tag ] )( $value, ...$args ) : $value;
				}
			);
			Functions\when( 'do_action' )->justReturn( null );
			Functions\when( 'add_action' )->justReturn( null );
			Functions\when( 'did_action' )->justReturn( 0 );
			Functions\when( 'sanitize_key' )->alias( static fn( string $value ): string => strtolower( preg_replace( '/[^a-z0-9_\\-]/', '', $value ) ) );
			Functions\when( 'sanitize_text_field' )->alias( 'strip_tags' );
			Functions\when( 'current_user_can' )->alias( fn( string $capability ): bool => 'manage_woocommerce' === $capability && $this->can_manage_woocommerce );
			Functions\when( 'woocommerce_store_api_register_endpoint_data' )->alias(
				function ( array $definition ): void {
					$this->endpoint_definitions[ $definition['namespace'] ] = $definition;
				}
			);
		}

		/** @return void */
		protected function tearDown(): void {
			Order_Amount::reset();
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			$this->reset_hidden_reasons();
			$this->reset_hidden_reason_plugins();
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug  = [];
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$errors = [];
			unset( $GLOBALS['woocommerce'] );
			parent::tearDown();
		}

		/**
		 * @param array $overrides package overrides.
		 * @return array
		 */
		private function package( array $overrides = [] ): array {
			return array_merge(
				[
					'contents'      => [
						'a' => [
							'product_id'   => 10,
							'variation_id' => 0,
							'quantity'     => 2,
						],
					],
					'contents_cost' => 100,
					'destination'   => [
						'country'  => 'RU',
						'state'    => 'MOW',
						'city'     => 'Moscow',
						'postcode' => '101000',
					],
				],
				$overrides
			);
		}

		/** @return Shipping_Rate */
		private function rate(): Shipping_Rate {
			return new Shipping_Rate( 'rate-cache-method', 'rate-cache-method:1', 'Courier', 350, null, [ 'days' => 3 ], [ 'description' => 'Fast' ] );
		}

		/** @return Woodev_Test_Shipping_Method_For_Rate_Cache */
		private function method(): Woodev_Test_Shipping_Method_For_Rate_Cache {
			$method            = new Woodev_Test_Shipping_Method_For_Rate_Cache();
			$method->next_rate = $this->rate();

			return $method;
		}

		/**
		 * A pickup method with nothing chosen on the map yet.
		 *
		 * @param string $locality the settlement locality its pickup handler names, '' for none.
		 * @return Woodev_Test_Shipping_Method_For_Rate_Cache
		 */
		private function pickup_method( string $locality ): Woodev_Test_Shipping_Method_For_Rate_Cache {
			$handler = Mockery::mock( \Woodev\Framework\Shipping\Pickup\Pickup_Handler::class );
			$handler->shouldReceive( 'get_selected_point_for_method' )->andReturn(
				[
					'locality' => $locality,
					'type'     => 'pvz',
					'point_id' => '',
				]
			);

			$method                 = $this->method();
			$method->delivery_type  = Shipping_Method::TYPE_PICKUP;
			$method->pickup_handler = $handler;

			return $method;
		}

		/**
		 * @param Location_Record|null $settlement the settlement-level record.
		 * @param Location_Record|null $current    the current record.
		 * @return Location_Service
		 */
		private function location( ?Location_Record $settlement, ?Location_Record $current ): Location_Service {
			$service = Mockery::mock( Location_Service::class );
			$service->shouldReceive( 'get_customer_record_at' )->with( Location_Record::LEVEL_SETTLEMENT, 'RU' )->andReturn( $settlement );
			$service->shouldReceive( 'get_customer_record' )->with( 'RU' )->andReturn( null === $current ? null : [ 'record' => $current ] );

			return $service;
		}

		/**
		 * @param string $key   record key.
		 * @param string $level record level.
		 * @return Location_Record
		 */
		private function record( string $key, string $level ): Location_Record {
			return Location_Record::from_array(
				[
					'key'         => $key,
					'provider_id' => 'test',
					'level'       => $level,
					'country'     => 'RU',
					'label'       => 'Ivanovka',
				]
			);
		}

		/**
		 * @param Woodev_Test_Shipping_Method_For_Rate_Cache $method  method.
		 * @param array                                      $package package.
		 * @return string
		 */
		private function key( $method, array $package ): string {
			return (string) ( new Shipping_Rate_Cache() )->build_key( $method, $package );
		}

		/** @return void */
		public function test_second_calculation_is_served_from_the_cache(): void {
			$method = $this->method();

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 1, $method->carrier_calls, 'the carrier is asked once' );
			$this->assertSame( 2, $method->added, 'both calculations still add the rate' );
			$this->assertCount( 1, $this->store );
		}

		/** @return void */
		public function test_a_hit_restores_the_whole_rate(): void {
			$cache  = new Shipping_Rate_Cache();
			$method = $this->method();

			$this->assertNull( $cache->get( $method, $this->package() ) );
			$this->assertTrue( $cache->put( $method, $this->package(), $this->rate() ) );

			$restored = $cache->get( $method, $this->package() );

			$this->assertInstanceOf( Shipping_Rate::class, $restored );
			$this->assertEquals( $this->rate()->to_array(), $restored->to_array() );
			$this->assertSame( 'Fast', $restored->get_arg( 'description' ) );
			$this->assertSame( 350, $restored->get_cost() );
		}

		/**
		 * #2010: a rate made free for the customer comes back from the cache still knowing what the carrier asked.
		 *
		 * @return void
		 */
		public function test_a_hit_restores_the_carrier_cost(): void {
			$cache  = new Shipping_Rate_Cache();
			$method = $this->method();

			$this->assertTrue( $cache->put( $method, $this->package(), $this->rate()->with_cost( 0 ) ) );

			$restored = $cache->get( $method, $this->package() );

			$this->assertSame( 0, $restored->get_cost() );
			$this->assertSame( 350.0, $restored->get_carrier_cost() );
		}

		/** @return void */
		public function test_a_carrier_exception_is_not_cached(): void {
			$method                 = $this->method();
			$method->next_exception = new \Woodev_Plugin_Exception( 'carrier down' );
			$this->can_manage_woocommerce = true;
			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];

			$method->calculate_shipping( $package );

			$this->assertSame( [], $this->store );
			$this->assertSame( 'rate_calculation_failed', Shipping_Method::get_hidden_reasons()[$this->hidden_key( $package )]['reason_code'] );

			$method->next_exception = null;
			$method->calculate_shipping( $package );

			$this->assertSame( 2, $method->carrier_calls, 'a failure is retried, not remembered' );
			$this->assertCount( 1, $this->store );
		}

		/** @return void */
		public function test_reported_hidden_reason_is_package_scoped_and_reset_on_recalculation(): void {
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$this->can_manage_woocommerce = true;
			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];

			$method->calculate_shipping( $package );
			$reasons = Shipping_Method::get_hidden_reasons();
			$this->assertSame( 'no_service', $reasons[$this->hidden_key( $package )]['reason_code'] );
			$this->assertSame( 'No service in this area.', $reasons[$this->hidden_key( $package )]['message'] );

			$method->report_hidden = false;
			$method->calculate_shipping( $package );
			$this->assertArrayNotHasKey( $this->hidden_key( $package ), Shipping_Method::get_hidden_reasons() );
		}

		/**
		 * #1557: the reason reaches the log for a buyer too (not a store manager), once per code in a request.
		 *
		 * @return void
		 */
		public function test_a_hidden_reason_is_logged_once_per_code_even_for_a_buyer(): void {
			$method                       = $this->method();
			$method->next_rate            = null;
			$method->report_hidden        = true;
			$this->can_manage_woocommerce = false;
			$package                      = $this->package();

			$method->calculate_shipping( $package );
			$method->calculate_shipping( $package );

			$this->assertSame(
				[ 'The shipping method "Rate Cache Method" is hidden (no_service): No service in this area.' ],
				Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug_lines
			);
			$this->assertSame( [], Shipping_Method::get_hidden_reasons(), 'the buyer still gets no admin hint' );

			$method->report_hidden( 'another_reason', 'Second reason.' );
			$method->report_hidden( 'another_reason', 'Second reason.' );

			$this->assertCount( 2, Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug_lines );
			$this->assertStringContainsString( '(another_reason): Second reason.', Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug_lines[1] );
		}

		/** @return void */
		public function test_an_empty_hidden_reason_is_not_logged(): void {
			$this->method()->report_hidden( 'no_service', '   ' );

			$this->assertSame( [], Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug_lines );
		}

		/**
		 * An order below the minimum is refused before the carrier, and the manager is told why (order-amount-limits).
		 * «Логирование» is on for this file's probe.
		 *
		 * @return void
		 */
		public function test_an_order_outside_the_amount_limits_is_reported_as_a_hidden_reason(): void {
			$method                           = $this->method();
			$method->supports                 = [ Shipping_Method::FEATURE_ORDER_AMOUNT_LIMITS ];
			$method->option_values            = [ 'min_order_cost' => '500' ];
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package( [ 'contents_cost' => 400 ] );
			$GLOBALS['woocommerce']->packages = [ $package ];

			$method->calculate_shipping( $package );

			$this->assertSame( 0, $method->carrier_calls, 'an order below the minimum never reaches the carrier' );
			$reason = Shipping_Method::get_hidden_reasons()[ $this->hidden_key( $package ) ];
			$this->assertSame( 'order_amount', $reason['reason_code'] );
			$this->assertSame( 'сумма заказа ниже минимума метода (от 500)', $reason['message'] );
		}

		/** @return void */
		public function test_an_order_inside_the_amount_limits_reports_no_hidden_reason(): void {
			$method                           = $this->method();
			$method->supports                 = [ Shipping_Method::FEATURE_ORDER_AMOUNT_LIMITS ];
			$method->option_values            = [ 'min_order_cost' => '500' ];
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package( [ 'contents_cost' => 600 ] );
			$GLOBALS['woocommerce']->packages = [ $package ];

			$method->calculate_shipping( $package );

			$this->assertSame( 1, $method->carrier_calls );
			$this->assertSame( [], Shipping_Method::get_hidden_reasons() );
		}

		/** @return void */
		public function test_checkout_renderer_shows_reasons_only_to_managers(): void {
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$this->can_manage_woocommerce = true;
			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$method->calculate_shipping( $package );

			$this->can_manage_woocommerce = true;
			ob_start();
			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::render_hidden_shipping_reasons();
			$admin_markup = (string) ob_get_clean();
			$this->assertStringContainsString( 'No service in this area.', $admin_markup );
			$document = new \DOMDocument();
			$document->loadHTML( '<table><tfoot>' . $admin_markup . '</tfoot></table>' );
			$xpath = new \DOMXPath( $document );
			$this->assertSame( 1, $xpath->query( '//tfoot/tr[contains(@class,"woodev-hidden-shipping-reasons-row")]/td/ul[contains(@class,"woodev-hidden-shipping-reasons")]' )->length );

			$this->can_manage_woocommerce = false;
			ob_start();
			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::render_hidden_shipping_reasons();
			$this->assertSame( '', (string) ob_get_clean() );
		}

		/** @return void */
		public function test_store_api_extension_data_is_admin_only(): void {
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$this->can_manage_woocommerce = true;
			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$method->calculate_shipping( $package );

			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::register_hidden_reason_endpoint_data();
			$data_callback = $this->endpoint_definitions['woodev-shipping-hidden-reasons']['data_callback'];
			$this->can_manage_woocommerce = true;
			$this->assertSame( [ 'messages' => [ 'Скрыт: «Rate Cache Method» — No service in this area.' ] ], $data_callback() );
			$this->can_manage_woocommerce = false;
			$this->assertSame( [ 'messages' => [] ], $data_callback() );
		}

		/** @return void */
		public function test_hidden_reasons_survive_a_session_cached_rate_render_without_recalculation(): void {
			$this->can_manage_woocommerce = true;
			$session = $GLOBALS['woocommerce']->session;
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$package = $this->package();
			$package['contents']['a']['data'] = (object) [ 'title' => 'Product object' ];
			$package['rates'] = [ 'another-method' => (object) [ 'cost' => 100 ] ];
			$GLOBALS['woocommerce']->packages = [ $package ];
			$method->calculate_shipping( $package );

			$this->assertArrayNotHasKey( 'context', $session->get( 'woodev_shipping_hidden_reasons' )[ $this->hidden_key( $package ) ] );
			$this->assertSame( [ 'diagnostic' => 'request only' ], Shipping_Method::get_hidden_reasons()[ $this->hidden_key( $package ) ]['context'] );

			// A new Store API request has a fresh PHP process: only WooCommerce's session survives.
			$this->reset_hidden_reasons();
			$this->assertSame( 'No service in this area.', Shipping_Method::get_hidden_reasons()[$this->hidden_key( $package )]['message'] );

			// A subsequent calculation clears the old session entry before any new reason is reported.
			$method->report_hidden = false;
			$method->calculate_shipping( $package );
			$this->assertArrayNotHasKey( $this->hidden_key( $package ), Shipping_Method::get_hidden_reasons() );
			unset( $GLOBALS['woocommerce'] );
		}

		/** @return void */
		public function test_hidden_reason_registry_keys_distinguish_method_instances(): void {
			$first = $this->method();
			$first->next_rate = null;
			$first->report_hidden = true;
			$second = $this->method();
			$second->instance_id = 2;
			$second->next_rate = null;
			$second->report_hidden = true;
			$this->can_manage_woocommerce = true;
			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];

			$first->calculate_shipping( $package );
			$second->calculate_shipping( $package );

			$this->assertArrayHasKey( $this->hidden_key( $package ), Shipping_Method::get_hidden_reasons() );
			$this->assertArrayHasKey( $this->hidden_key( $package, 2 ), Shipping_Method::get_hidden_reasons() );
		}

		/**
		 * A hidden probe: instance `$instance_id`, titled `$title`, reporting `$reason`.
		 *
		 * @param int    $instance_id WooCommerce instance id.
		 * @param string $title       Instance title.
		 * @param string $reason      Reason text.
		 * @return Woodev_Test_Shipping_Method_For_Rate_Cache
		 */
		private function hidden_method( int $instance_id, string $title, string $reason = 'No service in this area.' ): Woodev_Test_Shipping_Method_For_Rate_Cache {
			$method                = $this->method();
			$method->next_rate     = null;
			$method->report_hidden = true;
			$method->instance_id   = $instance_id;
			$method->instance_title = $title;
			$method->reason_text    = $reason;

			return $method;
		}

		/**
		 * The checkout hint's <li> texts, as the classic renderer prints them.
		 *
		 * @return string[]
		 */
		private function rendered_hint_lines(): array {
			ob_start();
			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::render_hidden_shipping_reasons();
			$markup = (string) ob_get_clean();
			if ( '' === $markup ) {
				return [];
			}
			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="utf-8"?><table><tfoot>' . $markup . '</tfoot></table>' );
			$lines = [];
			foreach ( ( new \DOMXPath( $document ) )->query( '//ul[contains(@class,"woodev-hidden-shipping-reasons")]/li' ) as $item ) {
				$lines[] = $item->textContent;
			}

			return $lines;
		}

		/** @return void */
		public function test_hidden_reason_records_the_instance_title_beside_the_plugin_reason(): void {
			$this->can_manage_woocommerce = true;
			$package                      = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->hidden_method( 1, '  Доставка в пункт выдачи  ' )->calculate_shipping( $package );

			$reason = Shipping_Method::get_hidden_reasons()[ $this->hidden_key( $package ) ];
			$this->assertSame( 'Доставка в пункт выдачи', $reason['title'], 'the title the buyer sees, trimmed' );
			$this->assertSame( 'No service in this area.', $reason['message'], 'the plugin owns the reason text, the framework adds no title to it' );
			$this->assertSame( 'Доставка в пункт выдачи', $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' )[ $this->hidden_key( $package ) ]['title'], 'the title survives a session-cached render' );
		}

		/** @return void */
		public function test_a_non_string_title_is_recorded_as_empty(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$method                           = new class() extends Woodev_Test_Shipping_Method_For_Rate_Cache {
				/** @return mixed a third party's filtered value. */
				public function get_title() {
					return [ 'not', 'a', 'string' ];
				}
			};
			$method->next_rate                = null;
			$method->report_hidden            = true;
			$method->calculate_shipping( $package );

			$this->assertSame( '', Shipping_Method::get_hidden_reasons()[ $this->hidden_key( $package ) ]['title'] );
			$this->assertSame( [ 'No service in this area.' ], $this->rendered_hint_lines(), 'no title known: the bare reason, never a fatal' );
		}

		/** @return void */
		public function test_methods_that_share_a_reason_collapse_into_one_line_of_titles(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			foreach ( [ 1 => 'Пункт выдачи', 2 => 'Курьером до двери', 3 => 'Экспресс' ] as $instance_id => $title ) {
				$this->hidden_method( $instance_id, $title )->calculate_shipping( $package );
			}

			$expected = 'Скрыты: «Пункт выдачи», «Курьером до двери», «Экспресс» — No service in this area.';
			$this->assertSame( [ $expected ], $this->rendered_hint_lines(), 'classic checkout: three methods, one line' );

			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::register_hidden_reason_endpoint_data();
			$this->assertSame( [ 'messages' => [ $expected ] ], $this->endpoint_definitions['woodev-shipping-hidden-reasons']['data_callback'](), 'block checkout: the same single line' );
		}

		/** @return void */
		public function test_each_distinct_reason_gets_its_own_line_and_a_lone_method_is_singular(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->hidden_method( 1, 'Пункт выдачи', 'no points here.' )->calculate_shipping( $package );
			$this->hidden_method( 2, 'Курьером', 'courier does not take COD.' )->calculate_shipping( $package );
			$this->hidden_method( 3, 'Экспресс', 'no points here.' )->calculate_shipping( $package );

			$this->assertSame(
				[
					'Скрыты: «Пункт выдачи», «Экспресс» — no points here.',
					'Скрыт: «Курьером» — courier does not take COD.',
				],
				$this->rendered_hint_lines()
			);
		}

		/** @return void */
		public function test_two_instances_with_the_same_title_are_listed_once(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->hidden_method( 1, 'Пункт выдачи' )->calculate_shipping( $package );
			$this->hidden_method( 2, 'Пункт выдачи' )->calculate_shipping( $package );

			$this->assertSame( [ 'Скрыт: «Пункт выдачи» — No service in this area.' ], $this->rendered_hint_lines() );
		}

		/** @return void */
		public function test_a_reason_persisted_without_a_title_is_shown_as_the_bare_reason(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			// What a version that did not record titles left in the session (the plugin is booted: it is the title that is missing).
			Shipping_Method::register_hidden_reason_plugin( new Woodev_Test_Shipping_Plugin_For_Rate_Cache() );
			$GLOBALS['woocommerce']->session->set(
				'woodev_shipping_hidden_reasons',
				[
					$this->hidden_key( $package ) => [
						'package_hash' => explode( ':', $this->hidden_key( $package ), 2 )[0],
						'reason_code'  => 'no_service',
						'message'      => 'No service in this area.',
						'plugin_id'    => 'rate-cache',
					],
				]
			);

			$this->assertSame( [ 'No service in this area.' ], $this->rendered_hint_lines() );
		}

		/**
		 * The Store API payload as the block checkout receives it.
		 *
		 * @return string[]
		 */
		private function store_api_hint_lines(): array {
			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::register_hidden_reason_endpoint_data();

			return $this->endpoint_definitions['woodev-shipping-hidden-reasons']['data_callback']()['messages'];
		}

		/** @return void */
		public function test_the_hint_is_not_rendered_while_the_plugin_debug_mode_is_off(): void {
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug = [ 'rate-cache' => false ];
			$this->can_manage_woocommerce                      = true;
			$package                                           = $this->package();
			$GLOBALS['woocommerce']->packages                  = [ $package ];
			$this->hidden_method( 1, 'Пункт выдачи' )->calculate_shipping( $package );

			$this->assertSame( [], $this->rendered_hint_lines(), 'classic checkout: nothing' );
			$this->assertSame( [], $this->store_api_hint_lines(), 'block checkout: no messages' );
			$this->assertCount( 1, Shipping_Method::get_hidden_reasons(), 'the reason is still recorded — only its display is gated' );
		}

		/** @return void */
		public function test_the_hint_is_rendered_while_the_plugin_debug_mode_is_on(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->hidden_method( 1, 'Пункт выдачи' )->calculate_shipping( $package );
			$this->hidden_method( 2, 'Курьером' )->calculate_shipping( $package );

			$expected = 'Скрыты: «Пункт выдачи», «Курьером» — No service in this area.';
			$this->assertSame( [ $expected ], $this->rendered_hint_lines() );
			$this->assertSame( [ $expected ], $this->store_api_hint_lines() );
		}

		/** @return void */
		public function test_each_plugin_is_shown_only_while_its_own_debug_mode_is_on(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$other                            = $this->hidden_method( 2, 'Курьером', 'other carrier: no courier.' );
			$other->plugin_id                 = 'other-carrier';
			$this->hidden_method( 1, 'Пункт выдачи' )->calculate_shipping( $package );
			$other->calculate_shipping( $package );

			// carrier A on, carrier B off: only A's reason
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug = [ 'rate-cache' => true, 'other-carrier' => false ];
			$this->assertSame( [ 'Скрыт: «Пункт выдачи» — No service in this area.' ], $this->rendered_hint_lines() );
			$this->assertSame( [ 'Скрыт: «Пункт выдачи» — No service in this area.' ], $this->store_api_hint_lines() );

			// the other way round: only B's
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug = [ 'rate-cache' => false, 'other-carrier' => true ];
			$this->assertSame( [ 'Скрыт: «Курьером» — other carrier: no courier.' ], $this->rendered_hint_lines() );
			$this->assertSame( [ 'Скрыт: «Курьером» — other carrier: no courier.' ], $this->store_api_hint_lines() );

			// both on: both lines; both off: none
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug = [ 'rate-cache' => true, 'other-carrier' => true ];
			$this->assertCount( 2, $this->rendered_hint_lines() );
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug = [];
			$this->assertSame( [], $this->rendered_hint_lines() );
			$this->assertSame( [], $this->store_api_hint_lines() );
		}

		/** @return void */
		public function test_a_session_cached_reason_follows_the_debug_mode_of_the_moment(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->hidden_method( 1, 'Пункт выдачи' )->calculate_shipping( $package );
			$this->assertArrayHasKey( 'plugin_id', $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' )[ $this->hidden_key( $package ) ] );

			// A new request: only the session survives, no method of the plugin runs; the plugin boot registers it.
			$this->reset_hidden_reasons();
			$this->reset_hidden_reason_plugins();
			Shipping_Method::register_hidden_reason_plugin( new Woodev_Test_Shipping_Plugin_For_Rate_Cache() );

			$this->assertSame( [ 'Скрыт: «Пункт выдачи» — No service in this area.' ], $this->rendered_hint_lines() );
			// the merchant switches «Логирование» off: the cached reason disappears from the next render at once
			Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug = [ 'rate-cache' => false ];
			$this->assertSame( [], $this->rendered_hint_lines() );
		}

		/** @return void */
		public function test_a_reason_of_an_unknown_plugin_or_without_a_plugin_id_is_not_shown(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$hash                             = explode( ':', $this->hidden_key( $package ), 2 )[0];
			$GLOBALS['woocommerce']->session->set(
				'woodev_shipping_hidden_reasons',
				[
					$this->hidden_key( $package, 1 ) => [
						'package_hash' => $hash,
						'reason_code'  => 'no_service',
						'message'      => 'Written by a version that did not record the plugin.',
						'title'        => 'Старый',
					],
					$this->hidden_key( $package, 2 ) => [
						'package_hash' => $hash,
						'reason_code'  => 'no_service',
						'message'      => 'Plugin that never booted.',
						'title'        => 'Чужой',
						'plugin_id'    => 'not-booted',
					],
				]
			);

			$this->assertCount( 2, Shipping_Method::get_hidden_reasons() );
			$this->assertSame( [], $this->rendered_hint_lines() );
			$this->assertSame( [], $this->store_api_hint_lines() );
		}

		/** @return void */
		public function test_the_log_line_of_a_hidden_reason_is_written_whatever_the_debug_mode(): void {
			$this->can_manage_woocommerce     = true;
			$package                          = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];

			foreach ( [ true, false ] as $debug ) {
				Woodev_Test_Shipping_Plugin_For_Rate_Cache::$debug  = [ 'rate-cache' => $debug ];
				Woodev_Test_Shipping_Plugin_For_Rate_Cache::$errors = [];
				$this->reset_hidden_reasons();

				$method                 = $this->method();
				$method->next_rate      = null;
				$method->next_exception = new \Woodev_Plugin_Exception( 'carrier down' );
				$method->calculate_shipping( $package );

				$this->assertCount( 1, Woodev_Test_Shipping_Plugin_For_Rate_Cache::$errors, 'debug ' . ( $debug ? 'on' : 'off' ) . ': the failure reaches the log' );
				$this->assertStringContainsString( 'Rate calculation failed', Woodev_Test_Shipping_Plugin_For_Rate_Cache::$errors[0] );
				$this->assertSame( $debug ? 1 : 0, count( $this->rendered_hint_lines() ), 'the hint follows the debug mode' );
			}
		}

		/** @return void */
		public function test_package_changes_drop_stale_hints_even_when_the_method_is_not_recalculated(): void {
			$this->can_manage_woocommerce = true;
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$first_package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $first_package ];
			$method->calculate_shipping( $first_package );
			$this->assertCount( 1, Shipping_Method::get_hidden_reasons() );

			// A new request changes destination and quantity, without an artificial package_id.
			$this->reset_hidden_reasons();
			$second_package = $first_package;
			$second_package['destination']['city'] = 'Saint-Petersburg';
			$second_package['contents']['a']['quantity'] = 3;
			$GLOBALS['woocommerce']->packages = [ $second_package ];
			$method->report_hidden = false;
			$method->next_rate = $this->rate();
			$method->calculate_shipping( $second_package );
			$this->assertSame( 1, $method->added );
			ob_start();
			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::render_hidden_shipping_reasons();
			$this->assertSame( '', (string) ob_get_clean() );
			$this->assertSame( [], $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' ) );

			// Leaving the method's zone invokes no method calculation at all.
			$GLOBALS['woocommerce']->packages = [ $first_package ];
			$method->next_rate = null;
			$method->report_hidden = true;
			$method->calculate_shipping( $first_package );
			$GLOBALS['woocommerce']->packages = [ $second_package ];
			$this->assertSame( [], Shipping_Method::get_hidden_reasons() );
			$this->assertSame( [], $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' ) );
		}

		/** @return void */
		public function test_only_current_packages_are_kept_and_empty_cart_clears_storage(): void {
			$this->can_manage_woocommerce = true;
			$first_package = $this->package();
			$second_package = $this->package( [ 'contents_cost' => 200 ] );
			$GLOBALS['woocommerce']->packages = [ $first_package, $second_package ];
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$method->calculate_shipping( $first_package );
			$method->calculate_shipping( $second_package );
			$this->assertCount( 2, Shipping_Method::get_hidden_reasons() );

			$GLOBALS['woocommerce']->packages = [ $second_package ];
			$this->assertSame( [ $this->hidden_key( $second_package ) ], array_keys( Shipping_Method::get_hidden_reasons() ) );
			$this->assertCount( 1, $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' ) );
			$GLOBALS['woocommerce']->packages = [];
			$this->assertSame( [], Shipping_Method::get_hidden_reasons() );
			$this->assertSame( [], $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' ) );
		}

		/**
		 * WC 11's private hash ignores selected metadata and lets integrations ignore more fields.
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 * @return void
		 */
		public function test_wc11_hash_ignores_rate_objects_and_filtered_metadata(): void {
			define( 'WC_VERSION', '11.1.0' );
			$this->can_manage_woocommerce = true;
			$this->filters['woocommerce_shipping_package_hash_ignored_fields'] = static function ( array $fields ): array {
				return array_merge( $fields, [ 'merchant_display_name' ] );
			};
			$package = $this->package( [ 'package_id' => 42, 'merchant_display_name' => 'First name' ] );
			$package['contents']['a']['data'] = (object) [ 'title' => 'Product object' ];
			$package['rates'] = [ 'another-method' => (object) [ 'cost' => 100 ] ];
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$GLOBALS['woocommerce']->packages = [ $package ];
			$method->calculate_shipping( $package );

			// WC's hash input excludes these fields entirely, rather than hashing empty rates.
			$expected_input = $this->package();
			$expected_hash = 'wc_ship_' . md5( json_encode( $expected_input ) . 'shipping-generation-1' );
			$stored = $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' );
			$this->assertSame( $expected_hash, reset( $stored )['package_hash'] );
			$this->assertSame( [ $expected_hash . ':rate-cache-method:1' ], array_keys( Shipping_Method::get_hidden_reasons() ) );

			$this->reset_hidden_reasons();
			$package['package_id'] = 73;
			$package['merchant_display_name'] = 'Second name';
			$package['rates'] = [];
			$package['contents']['a']['data'] = (object) [ 'title' => 'Different product object' ];
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->assertCount( 1, Shipping_Method::get_hidden_reasons() );

			// An unignored package field still invalidates the diagnostic on WC 11.
			$package['contents_cost'] = 200;
			$GLOBALS['woocommerce']->packages = [ $package ];
			$this->assertSame( [], Shipping_Method::get_hidden_reasons() );
			$this->assertSame( [], $GLOBALS['woocommerce']->session->get( 'woodev_shipping_hidden_reasons' ) );
		}

		/** @return void */
		public function test_guest_calculation_records_nothing_and_never_writes_diagnostics_to_session(): void {
			$method = $this->method();
			$method->next_rate = null;
			$method->report_hidden = true;
			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];
			$method->calculate_shipping( $package );
			$method->next_exception = new \Woodev_Plugin_Exception( 'carrier down' );
			$method->calculate_shipping( $package );
			$this->assertSame( [], $GLOBALS['woocommerce']->session->data );
			$this->assertSame( 0, $GLOBALS['woocommerce']->session->writes );
			$this->can_manage_woocommerce = true;
			$this->assertSame( [], Shipping_Method::get_hidden_reasons() );
		}

		/** @return void */
		private function reset_hidden_reasons(): void {
			$property = new \ReflectionProperty( Shipping_Method::class, 'hidden_reasons' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, [] );
		}

		/** @return void */
		private function reset_logged_hidden_reasons(): void {
			$property = new \ReflectionProperty( Shipping_Method::class, 'logged_hidden_reasons' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, [] );
		}

		/**
		 * The plugin registry is process state like the reasons; a new test is a new process.
		 *
		 * @return void
		 */
		private function reset_hidden_reason_plugins(): void {
			$property = new \ReflectionProperty( Shipping_Method::class, 'hidden_reason_plugins' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, [] );
		}

		/**
		 * WC 7–10 computes this hash before methods run, with empty rates and no product objects.
		 *
		 * @param array $package Package data.
		 * @param int   $instance_id Method instance.
		 * @return string
		 */
		private function hidden_key( array $package, int $instance_id = 1 ): string {
			$package['rates'] = [];
			foreach ( $package['contents'] as $key => $item ) {
				unset( $package['contents'][ $key ]['data'] );
			}
			return 'wc_ship_' . md5( json_encode( $package ) . 'shipping-generation-1' ) . ':rate-cache-method:' . $instance_id;
		}

		/**
		 * Isolated: `Functions\when( 'has_block' )` defines the function for the rest of the process, which
		 * flips `Checkout_Surface::is_block_only()` past its `function_exists( 'has_block' )` guard in
		 * the pickup / checkout enqueue tests that run later (CI's reverse-order gate).
		 *
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 * @return void
		 */
		public function test_hidden_reason_script_is_enqueued_only_for_managers_on_block_checkout(): void {
			$this->can_manage_woocommerce = true;
			$has_checkout_block = false;
			$enqueued            = [];
			Functions\when( 'has_block' )->alias( static function () use ( &$has_checkout_block ): bool {
				return $has_checkout_block;
			} );
			Functions\when( 'has_shortcode' )->justReturn( false );
			Functions\when( 'get_post' )->justReturn( null );
			Functions\when( 'wc_get_page_id' )->justReturn( 0 );
			Functions\when( 'is_page' )->justReturn( false );
			Functions\when( 'plugins_url' )->alias( static fn( string $relative, string $file ): string => 'https://example.test/' . basename( $file ) );
			Functions\when( 'wp_enqueue_script' )->alias(
				static function ( string $handle, string $url, array $dependencies ) use ( &$enqueued ): void {
					$enqueued[] = [ $handle, $url, $dependencies ];
				}
			);

			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::enqueue_hidden_reason_script();
			$this->assertSame( [], $enqueued, 'classic checkout does not load the Store API renderer' );

			$has_checkout_block = true;
			\Woodev\Framework\Shipping\Checkout\Checkout_Handler::enqueue_hidden_reason_script();
			$this->assertSame( 'woodev-hidden-shipping-reasons', $enqueued[0][0] );
			$this->assertSame( [ 'wp-data' ], $enqueued[0][2] );
		}

		/** @return void */
		public function test_an_empty_result_is_not_cached(): void {
			$method            = $this->method();
			$method->next_rate = null;

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( [], $this->store );
			$this->assertSame( 2, $method->carrier_calls );
		}

		/** @return void */
		public function test_a_rate_supplied_by_the_pre_calculate_filter_is_neither_read_from_nor_written_to_the_cache(): void {
			$this->filters['woodev_shipping_method_pre_calculate_rate'] = fn() => $this->rate();

			$method = $this->method();
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 0, $method->carrier_calls );
			$this->assertSame( [], $this->store );
		}

		/** @return void */
		public function test_a_rate_that_carries_an_object_is_not_stored(): void {
			$cache = new Shipping_Rate_Cache();
			$rate  = new Shipping_Rate( 'rate-cache-method', 'rate-cache-method:1', 'Courier', 100, null, [ 'obj' => new \stdClass() ] );

			$this->assertFalse( $cache->put( $this->method(), $this->package(), $rate ) );
			$this->assertSame( [], $this->store );
		}

		/** @return array<string, array{0: array}> */
		public function package_changes(): array {
			return [
				'another product'         => [ [ 'contents' => [ 'a' => [ 'product_id' => 11, 'variation_id' => 0, 'quantity' => 2 ] ] ] ],
				'another variation'       => [ [ 'contents' => [ 'a' => [ 'product_id' => 10, 'variation_id' => 5, 'quantity' => 2 ] ] ] ],
				'another quantity'        => [ [ 'contents' => [ 'a' => [ 'product_id' => 10, 'variation_id' => 0, 'quantity' => 3 ] ] ] ],
				'an extra line'           => [
					[
						'contents' => [
							'a' => [ 'product_id' => 10, 'variation_id' => 0, 'quantity' => 2 ],
							'b' => [ 'product_id' => 12, 'variation_id' => 0, 'quantity' => 1 ],
						],
					],
				],
				'another contents cost'   => [ [ 'contents_cost' => 101 ] ],
				'another country'         => [ [ 'destination' => [ 'country' => 'BY', 'state' => 'MOW', 'city' => 'Moscow', 'postcode' => '101000' ] ] ],
				'another state'           => [ [ 'destination' => [ 'country' => 'RU', 'state' => 'SPE', 'city' => 'Moscow', 'postcode' => '101000' ] ] ],
				'another city'            => [ [ 'destination' => [ 'country' => 'RU', 'state' => 'MOW', 'city' => 'Tver', 'postcode' => '101000' ] ] ],
				'another postcode'        => [ [ 'destination' => [ 'country' => 'RU', 'state' => 'MOW', 'city' => 'Moscow', 'postcode' => '101001' ] ] ],
			];
		}

		/**
		 * @dataProvider package_changes
		 * @param array $change package override.
		 * @return void
		 */
		public function test_key_changes_with_every_package_input_that_matters( array $change ): void {
			$method = $this->method();

			$this->assertNotSame( $this->key( $method, $this->package() ), $this->key( $method, $this->package( $change ) ) );
		}

		/** @return void */
		public function test_key_ignores_cart_order_postcode_spacing_and_case(): void {
			$method = $this->method();
			$two    = [
				'a' => [ 'product_id' => 10, 'variation_id' => 0, 'quantity' => 2 ],
				'b' => [ 'product_id' => 12, 'variation_id' => 0, 'quantity' => 1 ],
			];

			$this->assertSame(
				$this->key( $method, $this->package( [ 'contents' => $two ] ) ),
				$this->key( $method, $this->package( [ 'contents' => array_reverse( $two, true ) ] ) )
			);
			$this->assertSame(
				$this->key( $method, $this->package( [ 'destination' => [ 'country' => 'GB', 'postcode' => 'sw1a 1aa' ] ] ) ),
				$this->key( $method, $this->package( [ 'destination' => [ 'country' => 'gb', 'postcode' => 'SW1A1AA' ] ] ) )
			);
		}

		/** @return void */
		public function test_key_changes_with_product_dimensions_weight_and_shipping_class(): void {
			$method = $this->method();

			$make = function ( array $values ): array {
				$product = Mockery::mock( 'WC_Product' );
				$product->shouldReceive( 'get_length' )->andReturn( $values['l'] );
				$product->shouldReceive( 'get_width' )->andReturn( $values['w'] );
				$product->shouldReceive( 'get_height' )->andReturn( $values['h'] );
				$product->shouldReceive( 'get_weight' )->andReturn( $values['kg'] );
				$product->shouldReceive( 'get_shipping_class_id' )->andReturn( $values['c'] );
				$product->shouldReceive( 'is_virtual' )->andReturn( $values['v'] ?? false );

				return $this->package( [ 'contents' => [ 'a' => [ 'product_id' => 10, 'variation_id' => 0, 'quantity' => 1, 'data' => $product ] ] ] );
			};

			$base = [ 'l' => '10', 'w' => '10', 'h' => '10', 'kg' => '1', 'c' => 0 ];
			$key  = $this->key( $method, $make( $base ) );

			$this->assertSame( $key, $this->key( $method, $make( $base ) ) );

			foreach ( [ 'l' => '11', 'w' => '11', 'h' => '11', 'kg' => '2', 'c' => 3, 'v' => true ] as $field => $value ) {
				$this->assertNotSame( $key, $this->key( $method, $make( array_merge( $base, [ $field => $value ] ) ) ), $field );
			}
		}

		/** @return void */
		public function test_key_changes_with_currency_instance_and_method(): void {
			$method = $this->method();
			$key    = $this->key( $method, $this->package() );

			$this->currency = 'USD';
			$this->assertNotSame( $key, $this->key( $method, $this->package() ) );
			$this->currency = 'RUB';

			$other              = $this->method();
			$other->instance_id = 2;
			$this->assertNotSame( $key, $this->key( $other, $this->package() ) );

			$other     = $this->method();
			$other->id = 'another-method';
			$this->assertNotSame( $key, $this->key( $other, $this->package() ) );
		}

		/** @return void */
		public function test_key_parts_filter_extends_the_key_and_a_non_array_return_is_ignored(): void {
			$method = $this->method();
			$key    = $this->key( $method, $this->package() );

			$this->filters['woodev_shipping_rate_cache_key_parts'] = static function ( array $parts ) {
				$parts['pickup_point'] = 'PVZ-1';

				return $parts;
			};
			$with_point = $this->key( $method, $this->package() );
			$this->assertNotSame( $key, $with_point );

			$this->filters['woodev_shipping_rate_cache_key_parts'] = static fn() => 'garbage';
			$this->assertSame( $key, $this->key( $method, $this->package() ) );
		}

		/** @return void */
		public function test_changed_method_settings_invalidate_the_cache(): void {
			$method = $this->method();
			$option = $method->get_instance_option_key();

			$this->options[ $option ] = [ 'markup' => '10', 'title' => 'Courier' ];

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 1, $method->carrier_calls );

			$this->options[ $option ] = [ 'markup' => '20', 'title' => 'Courier' ];
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls, 'new settings, new key' );

			// Key order inside the settings does not matter.
			$this->options[ $option ] = [ 'title' => 'Courier', 'markup' => '20' ];
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls );
		}

		/**
		 * #1571: a shop filter may answer a setting per buyer; each answer is its own entry.
		 *
		 * @return void
		 */
		public function test_a_filtered_instance_setting_moves_the_key(): void {
			$method                                              = $this->method();
			$method->instance_form_fields                        = [ 'fee' => [ 'default' => '0' ] ];
			$this->options[ $method->get_instance_option_key() ] = [ 'title' => 'Courier' ];

			$unfiltered = $this->key( $method, $this->package() );
			$this->assertArrayNotHasKey( 'filtered_settings', $method->get_rate_cache_context( $this->package() ) );

			$hook = 'woocommerce_shipping_rate-cache-method_instance_option';
			$fee  = '10';

			Functions\when( 'has_filter' )->alias( static fn( $tag ) => $tag === $hook );
			$this->filters[ $hook ] = static function ( $value, $key ) use ( &$fee ) {
				return 'fee' === $key ? $fee : $value;
			};

			$retail = $this->key( $method, $this->package() );
			$this->assertNotSame( '', $retail );

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 1, $method->carrier_calls, 'the same answer is the same entry' );

			$fee = '20';
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls, 'another buyer, another entry' );

			$this->assertNotSame( $unfiltered, $retail );
			$this->assertNotSame( $retail, $this->key( $method, $this->package() ) );
			$this->assertSame(
				[
					'title' => 'Courier',
					'fee'   => '20',
				],
				$method->get_rate_cache_context( $this->package() )['filtered_settings'],
				'a never-saved field is filtered from its default'
			);
		}

		/** @return void */
		public function test_woocommerce_writing_into_the_settings_it_read_does_not_move_the_key(): void {
			$method = $this->method();
			$saved  = [ 'cost' => '' ];

			$this->options[ $method->get_instance_option_key() ] = $saved;
			$method->instance_settings                           = $saved;
			// a stored '' read with a fallback, and the default of a field the saved row never had
			$method->settings_writes = [ 'cost' => '0', 'free_before_discount' => 'no' ];

			$before = $this->key( $method, $this->package() );

			$method->calculate_shipping( $this->package() );

			$this->assertSame( $method->settings_writes, $method->instance_settings, 'the array was written into' );
			$this->assertSame( $before, $this->key( $method, $this->package() ), 'get() and put() name the same entry' );

			$method->calculate_shipping( $this->package() );
			$this->assertSame( 1, $method->carrier_calls );
		}

		/** @return void */
		public function test_a_method_with_no_instance_reads_no_settings_option(): void {
			$method            = new class() extends Woodev_Test_Shipping_Method_For_Rate_Cache {
				/** @return string what WooCommerce answers without an instance id. */
				public function get_instance_option_key() {
					return '';
				}
			};
			$this->options[''] = [ 'markup' => '10' ];

			$this->assertSame( [], $method->get_rate_cache_context( $this->package() )['settings'] );
		}

		/** @return void */
		public function test_the_enabled_filter_switches_the_cache_off(): void {
			$this->filters['woodev_shipping_rate_cache_enabled'] = static fn() => false;

			$method = $this->method();
			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 2, $method->carrier_calls );
			$this->assertSame( [], $this->store );
		}

		/** @return void */
		public function test_the_ttl_defaults_to_ten_minutes_is_filterable_and_zero_disables(): void {
			$method = $this->method();
			$method->calculate_shipping( $this->package() );
			$this->assertSame( [ 600 ], $this->ttls );

			$this->store = [];
			$this->ttls  = [];
			$this->filters['woodev_shipping_rate_cache_ttl'] = static fn() => 120;
			$method->calculate_shipping( $this->package() );
			$this->assertSame( [ 120 ], $this->ttls );

			$this->store = [];
			$this->ttls  = [];
			$this->filters['woodev_shipping_rate_cache_ttl'] = static fn() => 0;
			$method->calculate_shipping( $this->package() );
			$this->assertSame( [], $this->store );

			$this->filters['woodev_shipping_rate_cache_ttl'] = static fn() => 'soon';
			$this->assertSame( 600, ( new Shipping_Rate_Cache() )->get_ttl( $method, $this->package() ) );
		}

		/** @return void */
		public function test_a_malformed_stored_entry_is_a_miss(): void {
			$cache  = new Shipping_Rate_Cache();
			$method = $this->method();
			$key    = $this->key( $method, $this->package() );

			foreach ( [ 'string', [ 'v' => 99, 'rate' => [] ], [ 'v' => 1, 'rate' => [ 'id' => '' ] ], [ 'v' => 1, 'rate' => [ 'method_id' => '', 'id' => '', 'label' => 'x', 'cost' => 1 ] ] ] as $bad ) {
				$this->store[ $key ] = $bad;
				$this->assertNull( $cache->get( $method, $this->package() ) );
			}
		}

		/** @return array{0: array, 1: Mockery\MockInterface} a one-line package around a product mock. */
		private function package_with_product( bool $virtual = false ): array {
			$product = Mockery::mock( 'WC_Product' );
			$product->shouldReceive( 'get_length' )->andReturn( '10' );
			$product->shouldReceive( 'get_width' )->andReturn( '10' );
			$product->shouldReceive( 'get_height' )->andReturn( '10' );
			$product->shouldReceive( 'get_weight' )->andReturn( '1' );
			$product->shouldReceive( 'get_shipping_class_id' )->andReturn( 0 );
			$product->shouldReceive( 'is_virtual' )->andReturn( $virtual );

			return [ $this->package( [ 'contents' => [ 'a' => [ 'product_id' => 10, 'variation_id' => 0, 'quantity' => 1, 'data' => $product ] ] ] ), $product ];
		}

		/**
		 * A product with no dimensions of its own, in a cart line, as the cache reads it.
		 *
		 * @param array<string,string> $own the product's own values by `l`, `w`, `h`, `kg`.
		 * @return array the package.
		 */
		private function package_with_dimensions( array $own ): array {
			$product = Mockery::mock( 'WC_Product' );
			$product->shouldReceive( 'get_length' )->andReturn( $own['l'] ?? '' );
			$product->shouldReceive( 'get_width' )->andReturn( $own['w'] ?? '' );
			$product->shouldReceive( 'get_height' )->andReturn( $own['h'] ?? '' );
			$product->shouldReceive( 'get_weight' )->andReturn( $own['kg'] ?? '' );
			$product->shouldReceive( 'get_shipping_class_id' )->andReturn( 0 );
			$product->shouldReceive( 'is_virtual' )->andReturn( false );

			return $this->package( [ 'contents' => [ 'a' => [ 'product_id' => 10, 'variation_id' => 0, 'quantity' => 1, 'data' => $product ] ] ] );
		}

		/**
		 * #955: the key follows what is PACKED. A changed store default is a new key for a product that
		 * relies on it, and a product that spells the default out shares the key of one that relies on it.
		 *
		 * @return void
		 */
		public function test_key_reflects_the_effective_dimensions_with_the_store_defaults(): void {
			$method = $this->method();

			$bare = $this->package_with_dimensions( [] );
			$none = $this->key( $method, $bare );

			$this->options['woodev_default_dimensions_default_length'] = '30';
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			$with_default = $this->key( $method, $bare );

			$this->assertNotNull( $none );
			$this->assertNotSame( $none, $with_default, 'a default length is a new key for a product without one' );

			$this->assertSame(
				$with_default,
				$this->key( $method, $this->package_with_dimensions( [ 'l' => '30' ] ) ),
				'a product with the default spelled out packs the same'
			);
			$this->assertNotSame(
				$with_default,
				$this->key( $method, $this->package_with_dimensions( [ 'l' => '31' ] ) ),
				'a product with its own length does not follow the default'
			);

			$own_before = $this->key( $method, $this->package_with_dimensions( [ 'l' => '31' ] ) );

			$this->options['woodev_default_dimensions_default_length'] = '40';
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			$this->assertNotSame( $with_default, $this->key( $method, $bare ), 'a changed default changes the key' );
			$this->assertSame(
				$own_before,
				$this->key( $method, $this->package_with_dimensions( [ 'l' => '31' ] ) ),
				'a product with its own length is unaffected by the default'
			);
		}

		/** @return void */
		public function test_a_method_that_did_not_opt_in_never_touches_a_transient(): void {
			$method           = $this->method();
			$method->supports = [];

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertFalse( $method->supports_rate_cache() );
			$this->assertSame( 2, $method->carrier_calls );
			$this->assertSame( 0, $this->transient_calls, 'no get_transient / set_transient at all' );
			$this->assertSame( [], $this->store );

			// The filter can veto the cache, never force it on.
			$this->filters['woodev_shipping_rate_cache_enabled'] = static fn() => true;
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 0, $this->transient_calls );
		}

		/** @return void */
		public function test_opting_in_with_add_support_turns_the_cache_on(): void {
			$method           = $this->method();
			$method->supports = [];
			$method->supports[] = Shipping_Method::FEATURE_RATE_CACHE;

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertTrue( $method->supports_rate_cache() );
			$this->assertSame( 1, $method->carrier_calls );
		}

		/** @return void */
		public function test_a_changed_pickup_point_is_a_different_key_and_the_old_point_still_hits(): void {
			$point   = [ 'locality' => 'moscow', 'type' => 'pvz', 'point_id' => 'A' ];
			$handler = Mockery::mock( \Woodev\Framework\Shipping\Pickup\Pickup_Handler::class );
			$handler->shouldReceive( 'get_selected_point_for_method' )->with( 'rate-cache-method' )->andReturnUsing(
				static function () use ( &$point ) {
					return $point;
				}
			);

			$method                 = $this->method();
			$method->pickup_handler = $handler;

			$method->next_rate = new Shipping_Rate( 'rate-cache-method', 'rate-cache-method:1', 'PVZ', 100 );
			$method->calculate_shipping( $this->package() );

			$point             = [ 'locality' => 'moscow', 'type' => 'pvz', 'point_id' => 'B' ];
			$method->next_rate = new Shipping_Rate( 'rate-cache-method', 'rate-cache-method:1', 'PVZ', 250 );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls, 'point B is a new key — the carrier is asked again' );

			$point = [ 'locality' => 'moscow', 'type' => 'pvz', 'point_id' => 'A' ];
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls, 'point A is served from its own entry' );

			// Same point id in another locality / of another type is another point.
			$a = $this->key( $method, $this->package() );
			$point = [ 'locality' => 'tver', 'type' => 'pvz', 'point_id' => 'A' ];
			$this->assertNotSame( $a, $this->key( $method, $this->package() ) );
			$point = [ 'locality' => 'moscow', 'type' => 'postamat', 'point_id' => 'A' ];
			$this->assertNotSame( $a, $this->key( $method, $this->package() ) );
		}

		/** @return void */
		public function test_a_method_without_a_pickup_type_gets_a_null_pickup_part(): void {
			$handler = Mockery::mock( \Woodev\Framework\Shipping\Pickup\Pickup_Handler::class );
			$handler->shouldReceive( 'get_selected_point_for_method' )->andReturn( null );

			$method                 = $this->method();
			$method->pickup_handler = $handler;

			$this->assertNull( $method->get_rate_cache_context( $this->package() )['pickup'] );
			$this->assertNull( $this->method()->get_rate_cache_context( $this->package() )['pickup'], 'no handler at all' );
		}

		/** @return void */
		public function test_the_chosen_payment_method_is_part_of_the_key(): void {
			$method          = $this->method();
			$method->payment = 'bacs';
			$key             = $this->key( $method, $this->package() );

			$method->payment = 'cod';
			$cod             = $this->key( $method, $this->package() );
			$this->assertNotSame( $key, $cod );

			$method->calculate_shipping( $this->package() );
			$method->payment = 'bacs';
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls, 'COD → prepaid is a miss' );
		}

		/** @return array<string, array{0: array}> */
		public function street_changes(): array {
			return [
				'postcode'  => [ [ 'postcode' => '101001' ] ],
				'address'   => [ [ 'address' => 'Tverskaya 1' ] ],
				'address_1' => [ [ 'address_1' => 'Tverskaya 1' ] ],
				'address_2' => [ [ 'address_2' => 'flat 5' ] ],
			];
		}

		/**
		 * @dataProvider street_changes
		 * @param array $street street fields.
		 * @return void
		 */
		public function test_the_street_address_is_part_of_a_courier_key( array $street ): void {
			$method = $this->method();
			$base   = $this->package()['destination'];

			$this->assertNotSame(
				$this->key( $method, $this->package() ),
				$this->key( $method, $this->package( [ 'destination' => array_merge( $base, $street ) ] ) )
			);
		}

		/**
		 * @dataProvider street_changes
		 * @param array $street street fields.
		 * @return void
		 */
		public function test_typing_the_street_or_postcode_is_not_a_new_quote_for_a_pickup_method( array $street ): void {
			$method            = $this->pickup_method( 'test:moscow' );
			$method->next_rate = $this->rate();
			$base              = $this->package()['destination'];
			$typed                 = $this->package( [ 'destination' => array_merge( $base, $street ) ] );

			$this->assertSame( $this->key( $method, $this->package() ), $this->key( $method, $typed ) );

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $typed );

			$this->assertSame( 1, $method->carrier_calls );
		}

		/** @return array<string, array{0: array}> */
		public function settlement_changes(): array {
			return [
				'country' => [ [ 'country' => 'BY' ] ],
				'state'   => [ [ 'state' => 'SPE' ] ],
				'city'    => [ [ 'city' => 'Tver' ] ],
			];
		}

		/**
		 * @dataProvider settlement_changes
		 * @param array $change destination fields.
		 * @return void
		 */
		public function test_a_pickup_key_still_follows_the_settlement( array $change ): void {
			$method = $this->pickup_method( 'test:moscow' );
			$base   = $this->package()['destination'];

			$this->assertNotSame(
				$this->key( $method, $this->package() ),
				$this->key( $method, $this->package( [ 'destination' => array_merge( $base, $change ) ] ) )
			);
		}

		/** @return void */
		public function test_without_a_settlement_locality_two_same_named_settlements_do_not_share_a_pickup_rate(): void {
			$method                   = $this->pickup_method( '' );
			$method->next_rate        = $this->rate();
			$method->location_service = $this->location( null, $this->record( 'test:address-1', 'address' ) );
			$first                    = $this->package( [ 'destination' => [ 'country' => 'ru', 'state' => 'MOS', 'city' => 'Ivanovka', 'postcode' => '140001' ] ] );
			$second                   = $this->package( [ 'destination' => [ 'country' => 'ru', 'state' => 'MOS', 'city' => 'Ivanovka', 'postcode' => '142002' ] ] );

			$method->calculate_shipping( $first );
			$key = $this->key( $method, $first );

			$method->location_service = $this->location( null, $this->record( 'test:address-2', 'address' ) );
			$method->calculate_shipping( $second );

			$this->assertNotSame( $key, $this->key( $method, $second ) );
			$this->assertSame( 2, $method->carrier_calls );
		}

		/** @return void */
		public function test_without_a_settlement_locality_the_record_stands_for_the_postcode_and_street(): void {
			$method                   = $this->pickup_method( '' );
			$method->location_service = $this->location( null, $this->record( 'test:address-1', 'address' ) );
			$base                     = $this->package()['destination'];
			$typed                    = $this->package( [ 'destination' => array_merge( $base, [ 'postcode' => '101999', 'address_1' => 'Tverskaya 1' ] ) ] );

			$this->assertSame( $this->key( $method, $this->package() ), $this->key( $method, $typed ) );
			$this->assertSame( 'test:address-1', $method->get_rate_cache_context( $typed )['destination']['record'] );
		}

		/** @return void */
		public function test_a_settlement_record_is_preferred_when_the_pickup_part_names_no_locality(): void {
			$method                   = $this->method();
			$method->delivery_type    = Shipping_Method::TYPE_PICKUP;
			$method->location_service = $this->location( $this->record( 'test:settlement', 'settlement' ), $this->record( 'test:address-1', 'address' ) );

			$destination = $method->get_rate_cache_context( $this->package() )['destination'];

			$this->assertSame( 'test:settlement', $destination['record'] );
			$this->assertArrayNotHasKey( 'postcode', $destination );
		}

		/** @return array<string, array{0: string}> */
		public function records_that_name_no_settlement(): array {
			return [
				'no record'         => [ 'none' ],
				'a region only'     => [ 'region' ],
				'the lookup throws' => [ 'throws' ],
			];
		}

		/**
		 * @dataProvider records_that_name_no_settlement
		 * @param string $case what the location layer answers.
		 * @return void
		 */
		public function test_without_a_locality_or_a_record_the_postcode_stays_in_the_pickup_key( string $case ): void {
			$method = $this->pickup_method( '' );

			if ( 'none' === $case ) {
				$method->location_service = $this->location( null, null );
			} elseif ( 'region' === $case ) {
				$method->location_service = $this->location( null, $this->record( 'test:region', 'region' ) );
			}

			$base = $this->package()['destination'];

			$this->assertNotSame(
				$this->key( $method, $this->package() ),
				$this->key( $method, $this->package( [ 'destination' => array_merge( $base, [ 'postcode' => '101001' ] ) ] ) )
			);
			$this->assertSame(
				$this->key( $method, $this->package() ),
				$this->key( $method, $this->package( [ 'destination' => array_merge( $base, [ 'address_1' => 'Tverskaya 1' ] ) ] ) )
			);
		}

		/** @return void */
		public function test_prepaid_gateways_share_one_key_and_cash_on_delivery_has_its_own(): void {
			$method          = $this->method();
			$method->payment = 'bacs';
			$prepaid         = $this->key( $method, $this->package() );

			$method->payment = 'yookassa';
			$this->assertSame( $prepaid, $this->key( $method, $this->package() ), 'another prepaid gateway' );

			$method->payment = '';
			$this->assertSame( $prepaid, $this->key( $method, $this->package() ), 'nothing chosen yet' );

			$method->payment = 'cod';
			$this->assertNotSame( $prepaid, $this->key( $method, $this->package() ) );
		}

		/** @return void */
		public function test_a_gateway_added_to_the_cod_list_shares_the_cash_on_delivery_key(): void {
			$this->filters['woodev_shipping_insurance_cod_gateways'] = static fn( array $gateways ): array => array_merge( $gateways, [ 'card_on_receipt' ] );

			$method          = $this->method();
			$method->payment = 'cod';
			$cod             = $this->key( $method, $this->package() );

			$method->payment = 'card_on_receipt';
			$this->assertSame( $cod, $this->key( $method, $this->package() ) );
		}

		/** @return void */
		public function test_the_payment_on_the_package_wins_over_the_session_one(): void {
			$method          = $this->method();
			$method->payment = 'bacs';

			$this->assertNotSame(
				$this->key( $method, $this->package() ),
				$this->key( $method, $this->package( [ \Woodev\Framework\Shipping\Fee_Payments::PACKAGE_KEY => 'cod' ] ) )
			);
		}

		/** @return void */
		public function test_a_gateway_dependent_method_is_keyed_by_the_gateway_id(): void {
			$method = $this->method();
			$this->assertFalse( $method->supports_gateway_dependent_price() );

			$method->add_support( Shipping_Method::FEATURE_GATEWAY_DEPENDENT_PRICE );
			$this->assertTrue( $method->supports_gateway_dependent_price() );

			$method->payment = 'bacs';
			$bacs            = $this->key( $method, $this->package() );

			$method->payment = 'yookassa';
			$this->assertNotSame( $bacs, $this->key( $method, $this->package() ) );
		}

		/** @return void */
		public function test_a_markup_limited_to_some_gateways_splits_the_prepaid_key_by_its_answer(): void {
			$method = $this->method();
			$method->add_support( Shipping_Method::FEATURE_FEE_PAYMENTS );
			$method->option_values[ \Woodev\Framework\Shipping\Fee_Payments::OPTION_KEY ] = [ 'yookassa' ];

			$method->payment = 'bacs';
			$without_fee     = $this->key( $method, $this->package() );

			$method->payment = 'cheque';
			$this->assertSame( $without_fee, $this->key( $method, $this->package() ), 'both outside the list' );

			$method->payment = 'yookassa';
			$this->assertNotSame( $without_fee, $this->key( $method, $this->package() ), 'the fee applies' );
		}

		/** @return void */
		public function test_a_global_setting_added_through_the_context_seam_changes_the_key(): void {
			$method = new Woodev_Test_Shipping_Method_With_Origin();
			$method->next_rate = $this->rate();

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 1, $method->carrier_calls );

			$method->origin = 'SPE';
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls, 'a changed origin is a new key' );
			$this->assertSame( 'SPE', $method->get_rate_cache_context( $this->package() )['origin'] );
		}

		/** @return void */
		public function test_the_virtual_flag_and_the_store_units_are_part_of_the_key(): void {
			$method = $this->method();

			[ $physical ] = $this->package_with_product( false );
			[ $virtual ]  = $this->package_with_product( true );
			$this->assertNotSame( $this->key( $method, $physical ), $this->key( $method, $virtual ), 'virtual flag' );

			$this->options = [ 'woocommerce_dimension_unit' => 'cm', 'woocommerce_weight_unit' => 'kg' ];
			$base          = $this->key( $method, $physical );

			$this->options['woocommerce_dimension_unit'] = 'in';
			$this->assertNotSame( $base, $this->key( $method, $physical ), 'dimension unit' );

			$this->options['woocommerce_dimension_unit'] = 'cm';
			$this->options['woocommerce_weight_unit']    = 'lbs';
			$this->assertNotSame( $base, $this->key( $method, $physical ), 'weight unit' );
		}

		/** @return void */
		public function test_the_effective_packing_mode_is_part_of_the_key(): void {
			$method = $this->method();
			$base   = $this->key( $method, $this->package() );

			$method->supports[] = Shipping_Method::FEATURE_BOX_PACKING;
			$packing            = $this->key( $method, $this->package() );
			$this->assertNotSame( $base, $packing, 'box packing declared' );

			$method->option_values['packing_algorithm'] = \Woodev_Packer_Dispatcher::ALGORITHM_SINGLE;
			$this->assertNotSame( $packing, $this->key( $method, $this->package() ), 'algorithm read through get_option()' );
		}

		/**
		 * #1138: the store's boxes are what the `boxes` algorithm packs into — editing the list is a new quote,
		 * but only for a method that packs into it: the other algorithms ignore the list.
		 *
		 * @return void
		 */
		public function test_the_store_boxes_are_part_of_the_key_only_for_the_boxes_algorithm(): void {
			$method             = $this->method();
			$method->supports[] = Shipping_Method::FEATURE_BOX_PACKING;

			$method->option_values['packing_algorithm'] = \Woodev_Packer_Dispatcher::ALGORITHM_BOXES;
			$this->options['woodev_boxes_boxes']         = 'Small; 20; 15; 10';
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			$one_box = $this->key( $method, $this->package() );

			$this->options['woodev_boxes_boxes'] = "Small; 20; 15; 10\nBig; 40; 30; 20";
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			$this->assertNotSame( $one_box, $this->key( $method, $this->package() ), 'a box added to the list' );

			$method->option_values['packing_algorithm'] = \Woodev_Packer_Dispatcher::ALGORITHM_SEPARATELY;
			$separately                                 = $this->key( $method, $this->package() );
			$this->options['woodev_boxes_boxes']         = 'Other; 5; 5; 5';
			\Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests();
			$this->assertSame( $separately, $this->key( $method, $this->package() ), 'the list is not read by another algorithm' );
		}

		/** @return void */
		public function test_a_context_that_is_not_plain_finite_data_disables_caching(): void {
			$method = new Woodev_Test_Shipping_Method_With_Origin();
			$method->next_rate = $this->rate();
			$cache  = new Shipping_Rate_Cache();

			foreach ( [ 'INF' => INF, 'NAN' => NAN, 'object' => new \stdClass(), 'closure' => static fn() => 1, 'invalid UTF-8' => "\xB1\x31", 'nested INF' => [ 'a' => [ INF ] ] ] as $label => $bad ) {
				$method->origin = $bad;

				$this->assertNull( $cache->build_key( $method, $this->package() ), $label );
				$this->assertFalse( $cache->put( $method, $this->package(), $this->rate() ), $label );
			}

			$method->origin = INF;
			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 2, $method->carrier_calls, 'never a shared hash: both calls reach the carrier' );
			$this->assertSame( [], $this->store );
		}

		/** @return void */
		public function test_a_self_referencing_context_disables_caching_instead_of_recursing_forever(): void {
			$method            = new Woodev_Test_Shipping_Method_With_Origin();
			$method->next_rate = $this->rate();

			$loop         = [];
			$loop['self'] = &$loop;
			$method->origin = $loop;

			$this->assertNull( ( new Shipping_Rate_Cache() )->build_key( $method, $this->package() ) );

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 2, $method->carrier_calls, 'both calls reach the carrier and return rates' );
			$this->assertSame( [], $this->store );
		}

		/** @return void */
		public function test_a_context_nested_past_the_depth_limit_disables_caching_and_a_normal_one_still_caches(): void {
			$method            = new Woodev_Test_Shipping_Method_With_Origin();
			$method->next_rate = $this->rate();
			$cache             = new Shipping_Rate_Cache();

			$nest = static function ( int $levels ) {
				$value = 'leaf';

				for ( $i = 0; $i < $levels; $i++ ) {
					$value = [ 'n' => $value ];
				}

				return $value;
			};

			$method->origin = $nest( 8 );
			$this->assertNotNull( $cache->build_key( $method, $this->package() ), 'realistic nesting is hashed' );

			$method->origin = $nest( 5000 );
			$this->assertNull( $cache->build_key( $method, $this->package() ), 'absurd nesting is declined' );

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 2, $method->carrier_calls );
			$this->assertSame( [], $this->store );

			$method->origin = $nest( 8 );
			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 3, $method->carrier_calls, 'a normal nested context is cached after the first call' );
		}

		/** @return void */
		public function test_a_failed_encode_disables_caching_instead_of_hashing_an_empty_string(): void {
			Functions\when( 'wp_json_encode' )->justReturn( false );

			$method = $this->method();

			$this->assertNull( ( new Shipping_Rate_Cache() )->build_key( $method, $this->package() ) );

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 2, $method->carrier_calls );
			$this->assertSame( [], $this->store );
		}

		/** @return void */
		public function test_an_unplain_key_part_from_the_filter_disables_caching(): void {
			$this->filters['woodev_shipping_rate_cache_key_parts'] = static function ( array $parts ) {
				$parts['handle'] = fopen( 'php://memory', 'r' );

				return $parts;
			};

			$this->assertNull( ( new Shipping_Rate_Cache() )->build_key( $this->method(), $this->package() ) );
		}

		/** @return void */
		public function test_a_context_that_throws_disables_caching(): void {
			$method = new class() extends Woodev_Test_Shipping_Method_For_Rate_Cache {
				/**
				 * @param array $package package.
				 * @return array
				 */
				public function get_rate_cache_context( array $package ): array {
					throw new \RuntimeException( 'no session' );
				}
			};
			$method->next_rate = $this->rate();

			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 2, $method->carrier_calls );
			$this->assertSame( 0, count( $this->store ) );
		}

		/** @return void */
		public function test_a_hit_hands_back_the_current_package_not_the_stored_one(): void {
			$first  = $this->package();
			$second = $this->package( [ 'contents' => array_reverse( $first['contents'], true ), 'rates' => [ 'extra' => 'changed' ] ] );

			$method            = $this->method();
			$method->next_rate = new Shipping_Rate( 'rate-cache-method', 'rate-cache-method:1', 'Courier', 350, $first );

			$cache = new Shipping_Rate_Cache();
			$this->assertTrue( $cache->put( $method, $first, $method->next_rate ) );

			$hit = $cache->get( $method, $second );

			$this->assertNotNull( $hit, 'the extra package field is not part of the key' );
			$this->assertSame( $second, $hit->get_package(), 'rebuilt with the CURRENT package' );
			$this->assertSame( [], array_filter( $this->store, static fn( $entry ) => isset( $entry['rate']['package'] ) && is_array( $entry['rate']['package'] ) ), 'the package itself is never stored' );
		}

		/** @return void */
		public function test_a_rate_carrying_some_other_package_is_not_cached(): void {
			$method = $this->method();
			$other  = new Shipping_Rate( 'rate-cache-method', 'rate-cache-method:1', 'Courier', 350, [ 'contents' => [ 'x' => [ 'product_id' => 99 ] ] ] );

			$this->assertFalse( ( new Shipping_Rate_Cache() )->put( $method, $this->package(), $other ) );
			$this->assertSame( [], $this->store );
		}

		/**
		 * A paid plugin (a store product id) whose licence engine answers `$in_force`.
		 *
		 * @param bool $in_force whether the signed statement says the licence is in force.
		 * @return Woodev_Test_Shipping_Method_For_Rate_Cache
		 */
		private function licensed_method( bool $in_force ): Woodev_Test_Shipping_Method_For_Rate_Cache {
			$license = Mockery::mock( \Woodev_Plugins_License::class );
			$license->shouldReceive( 'is_license_in_force' )->andReturn( $in_force );
			$license->shouldReceive( 'schedule_claim_refresh' )->andReturn( false )->byDefault();

			$method              = $this->method();
			$method->download_id = 9001;
			$method->license     = $license;

			return $method;
		}

		/** @return void */
		public function test_a_licence_not_in_force_gives_no_rate_and_asks_the_carrier_nothing(): void {
			$method = $this->licensed_method( false );

			$method->calculate_shipping( $this->package() );

			$this->assertSame( 0, $method->added, 'no rate reaches the cart' );
			$this->assertSame( 0, $method->carrier_calls, 'the carrier is not even asked' );
		}

		/**
		 * Round 2: a key with no claim yet must not wait for the weekly check — the checkout that just refused asks for a
		 * background refresh (a cron event, never a licence-server call in the buyer's request).
		 *
		 * @return void
		 */
		public function test_a_refused_checkout_asks_for_a_background_claim_refresh_and_an_allowed_one_does_not(): void {
			$refused = $this->licensed_method( false );
			$refused->license->shouldReceive( 'schedule_claim_refresh' )->once()->andReturn( true );
			$refused->calculate_shipping( $this->package() );
			$this->assertSame( 0, $refused->added );

			$allowed = $this->licensed_method( true );
			$allowed->license->shouldReceive( 'schedule_claim_refresh' )->never();
			$allowed->calculate_shipping( $this->package() );
			$this->assertSame( 1, $allowed->added );
		}

		/** @return void */
		public function test_a_licence_in_force_leaves_the_rate_alone(): void {
			$method = $this->licensed_method( true );

			$method->calculate_shipping( $this->package() );

			$this->assertSame( 1, $method->added );
			$this->assertSame( 1, $method->carrier_calls );
		}

		/** @return void */
		public function test_a_plugin_without_a_store_product_is_never_gated(): void {
			$method          = $this->method(); // download id 0, and no licence engine to ask.
			$method->license = null;

			$method->calculate_shipping( $this->package() );

			$this->assertSame( 1, $method->added );
		}

		/** @return void */
		public function test_a_cached_rate_cannot_slip_through_when_the_licence_lapses(): void {
			$method = $this->licensed_method( true );
			$method->calculate_shipping( $this->package() );
			$this->assertSame( 1, $method->added );
			$this->assertCount( 1, $this->store, 'the rate is cached while the licence is in force' );

			$lapsed = $this->licensed_method( false );
			$lapsed->calculate_shipping( $this->package() );

			$this->assertSame( 0, $lapsed->added, 'the cache is behind the gate' );
		}

		/** @return void */
		public function test_a_manager_sees_why_the_method_is_hidden_and_the_buyer_sees_nothing(): void {
			Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://shop.test/wp-admin/' . $path );

			$package = $this->package();
			$GLOBALS['woocommerce']->packages = [ $package ];

			$this->can_manage_woocommerce = true;
			$this->licensed_method( false )->calculate_shipping( $package );

			$reason = Shipping_Method::get_hidden_reasons()[ $this->hidden_key( $package ) ];
			$this->assertSame( 'license_inactive', $reason['reason_code'] );
			$this->assertStringContainsString( 'лицензия плагина не действует', $reason['message'] );
			$this->assertStringContainsString( 'https://shop.test/wp-admin/admin.php?page=woodev-licenses', $reason['message'] );

			// The buyer: the same gate, no capability — nothing is recorded, nothing is readable.
			$this->reset_hidden_reasons();
			$this->can_manage_woocommerce = false;
			$method                       = $this->licensed_method( false );
			$method->calculate_shipping( $package );

			$this->assertSame( 0, $method->added );
			$this->assertSame( [], Shipping_Method::get_hidden_reasons() );
		}

		/** @return void */
		public function test_a_rate_without_a_package_stays_without_one_on_a_hit(): void {
			$cache  = new Shipping_Rate_Cache();
			$method = $this->method();

			$cache->put( $method, $this->package(), $this->rate() );

			$this->assertNull( $cache->get( $method, $this->package() )->get_package() );
		}

		/** @return void */
		public function test_the_calculated_rate_filter_runs_on_a_real_hit_with_the_restored_rate(): void {
			$seen = [];

			$this->filters['woodev_shipping_method_calculated_rate'] = static function ( $rate ) use ( &$seen ) {
				$seen[] = $rate->get_label() . ':' . $rate->get_cost();

				return new Shipping_Rate( $rate->get_method_id(), $rate->get_id(), $rate->get_label() . ' (filtered)', $rate->get_cost() + 10, $rate->get_package(), $rate->get_meta_data(), $rate->get_args() );
			};

			$method = $this->method();
			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );
			$method->calculate_shipping( $this->package() );

			$this->assertSame( 1, $method->carrier_calls );
			$this->assertSame( [ 'Courier:350', 'Courier:350', 'Courier:350' ], $seen, 'the filter sees the RAW rate every time: a filtered rate never poisons the cache' );
			$this->assertSame( 3, $method->added );
		}

		/**
		 * #2298: «доставка при получении» keys the cache only for a method whose class declares the capability.
		 *
		 * @return void
		 */
		public function test_a_method_that_does_not_collect_on_receipt_keeps_its_cache_identity(): void {
			$this->assertArrayNotHasKey( 'delivery_on_receipt', $this->method()->get_rate_cache_context( $this->package() ) );
		}

		/**
		 * #2298: a carrier may quote differently when it collects the delivery price, so the decision is part of the key.
		 *
		 * @return void
		 */
		public function test_a_collecting_method_keys_the_cache_by_whether_the_mode_applies(): void {
			$method = new class() extends Woodev_Test_Shipping_Method_For_Rate_Cache {
				/** @return bool */
				public static function declares_delivery_on_receipt(): bool {
					return true;
				}
			};

			$gateway = new class() extends \Woodev_Payment_Gateway {
				/** Bypasses the production constructor. */
				public function __construct() {}

				/**
				 * @param string $feature feature.
				 * @return bool
				 */
				public function supports( $feature ) {
					return self::FEATURE_DELIVERY_ON_RECEIPT === $feature;
				}

				/** @return string */
				public function get_option( $key, $empty_value = null ) {
					return 'yes';
				}

				/** @return array */
				protected function get_method_form_fields() {
					return [];
				}
			};

			$runtime = new class( $gateway ) {
				/** @var object|null */
				public $session = null;

				/** @var object */
				public $cart;

				/** @var object */
				private $gateway;

				/** @param object $gateway the gateway WooCommerce knows as `tbank`. */
				public function __construct( object $gateway ) {
					$this->gateway = $gateway;
					$this->cart    = new class() {
						/** @return float */
						public function get_cart_contents_total() {
							return 100.0;
						}
					};
				}

				/** @return object WooCommerce's gateway registry. */
				public function payment_gateways(): object {
					return new class( $this->gateway ) {
						/** @var object */
						private $gateway;

						/** @param object $gateway the gateway. */
						public function __construct( object $gateway ) {
							$this->gateway = $gateway;
						}

						/** @return array<string, object> */
						public function payment_gateways(): array {
							return [ 'tbank' => $this->gateway ];
						}
					};
				}
			};

			\Woodev\Framework\Shipping\Delivery_On_Receipt::use_runtime_for_tests( $runtime );

			try {
				$package = $this->package( [ 'chosen_payment_method' => 'tbank' ] );

				$this->assertFalse( $method->get_rate_cache_context( $package )['delivery_on_receipt'], 'no gateway has the switch saved' );

				$this->options[ \Woodev\Framework\Shipping\Delivery_On_Receipt::REGISTRY_OPTION ] = [ 'tbank' => true ];

				$this->assertTrue( $method->get_rate_cache_context( $package )['delivery_on_receipt'] );
			} finally {
				\Woodev\Framework\Shipping\Delivery_On_Receipt::reset();
			}
		}
	}
}
