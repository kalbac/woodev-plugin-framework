<?php
/**
 * PHPUnit Bootstrap File
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Licence tests sign claims with a fixture key, which the framework accepts only when this
// constant is defined (unit and integration suites alike).
defined( 'WOODEV_LICENSE_TEST_KEYS' ) || define( 'WOODEV_LICENSE_TEST_KEYS', true );

$test_suite = getenv( 'TEST_SUITE' ) ?: 'unit';

if ( 'integration' === $test_suite ) {
	bootstrap_integration_tests();
} else {
	// Load Patchwork BEFORE any framework source file. Brain Monkey only loads it
	// lazily at the first Monkey\setUp() — but PHPUnit loads every test file (and
	// the source files they require_once) at suite-BUILD time, before any setUp
	// runs, so call sites in those source files would never be instrumented and
	// the redefinable-internals from patchwork.json (function_exists, error_log)
	// could not be stubbed where it matters. Patchwork's own docs: load it as
	// early as possible.
	require_once dirname( __DIR__ ) . '/vendor/antecedent/patchwork/Patchwork.php';

	// Unit tests need ABSPATH defined (no WordPress loaded).
	defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

	// WordPress core time constants the licensing code relies on (no WP loaded).
	defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
	defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS );
	defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS );
	defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );
	defined( 'MONTH_IN_SECONDS' ) || define( 'MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS );
	defined( 'YEAR_IN_SECONDS' ) || define( 'YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS );

	// Minimal WP_Error stand-in for unit context (no WordPress loaded). Only the
	// (code, message, data) constructor + accessors the assertions touch. Guarded so
	// a real WP_Error wins if present and a sibling test file's stub is not redeclared.
	// Shared here so any single test file run in isolation has WP_Error available.
	if ( ! class_exists( 'WP_Error', false ) ) {
		class WP_Error {

			/** @var string */
			public $code;

			/** @var string */
			public $message;

			/** @var array<string, mixed> */
			public $data;

			/** @var string[] Every message, in the order it was added (see add()). */
			public $messages = array();

			/** @var string[] The code of each message, same order. */
			public $codes = array();

			/**
			 * @param string               $code    Error code.
			 * @param string               $message Error message.
			 * @param array<string, mixed> $data    Error data.
			 */
			public function __construct( $code = '', $message = '', $data = array() ) {
				$this->code    = $code;
				$this->message = $message;
				$this->data    = $data;

				if ( '' !== $message ) {
					$this->messages[] = $message;
					$this->codes[]    = $code;
				}
			}

			/**
			 * Adds a message. The first code/message stay the ones the single accessors report.
			 *
			 * @param string $code    Error code.
			 * @param string $message Error message.
			 * @param mixed  $data    Error data.
			 *
			 * @return void
			 */
			public function add( $code, $message, $data = '' ) {
				if ( '' === $this->code ) {
					$this->code    = $code;
					$this->message = $message;
				}

				$this->messages[] = $message;
				$this->codes[]    = $code;
			}

			/**
			 * @param string $code Error code.
			 *
			 * @return void
			 */
			public function remove( $code ) {
				foreach ( array_keys( $this->codes, $code, true ) as $index ) {
					unset( $this->codes[ $index ], $this->messages[ $index ] );
				}

				$this->codes    = array_values( $this->codes );
				$this->messages = array_values( $this->messages );

				if ( $this->code === $code ) {
					$this->code    = $this->codes[0] ?? '';
					$this->message = $this->messages[0] ?? '';
				}
			}

			/** @return string[] */
			public function get_error_codes() {
				return array_values( array_unique( $this->codes ) );
			}

			/** @return string[] */
			public function get_error_messages() {
				return $this->messages;
			}

			/** @return bool */
			public function has_errors() {
				return array() !== $this->messages;
			}

			/** @return string */
			public function get_error_code() {
				return $this->code;
			}

			/** @return string */
			public function get_error_message() {
				return $this->message;
			}

			/** @return array<string, mixed> */
			public function get_error_data() {
				return $this->data;
			}
		}
	}

	// Minimal WP_REST_Request stand-in for unit context (no WordPress loaded).
	//
	// SHARED ON PURPOSE (issue #140). Four test files used to declare their own
	// `WP_REST_Request`. Measured before changing anything, because the card's stated
	// mechanism turned out to be only half right:
	//
	//   LicenseCommandRestTest              GLOBAL         \WP_REST_Request
	//   LocationDefaultCountrySeamTest      namespaced     Woodev\Tests\Unit\Shipping\...
	//   LocationControllerTest              namespaced     Woodev\Tests\Unit\Shipping\Rest_Api\...
	//   PickupControllerTest                namespaced     SAME namespace as the line above
	//
	// So there was NO global-versus-namespaced race: the three shipping doubles were
	// made namespace-scoped deliberately, exactly to avoid colliding with the global one.
	// Two real problems remained, and this shared stub fixes both:
	//
	// 1. The last two share ONE namespace, so they are two declarations of one class and
	//    the first file loaded wins. Their bodies happen to be identical today, which is
	//    why nothing has broken yet — but the moment one needs a method the other lacks,
	//    PHPUnit's traversal order decides whether the suite passes.
	// 2. A namespace-scoped double CANNOT satisfy a global `\WP_REST_Request` parameter
	//    type. That — not a race — is why the REST callbacks in `Pickup_Controller`,
	//    `Field_Source_Controller` and `Location_Controller` carried no type declaration
	//    at all, and why adding the correct hint during SP-5 fatally broke four tests.
	//    The project's own "types on every parameter" rule (AGENT-RULES Rule 4) was being
	//    violated by a TEST, not by the code.
	//
	// One global stub, declared before any test file loads, removes both.
	//
	// The body below is the UNION of what those four declared, so every previous caller
	// keeps working:
	//   - `$body` / `get_body()`      — LicenseCommandRestTest
	//   - `get_param()`               — all three shipping tests, identical implementation
	//   - `get_header()`              — ditto; the seam test passed no headers and always
	//                                   got null, which an empty `$headers` reproduces
	//
	// ⚠ `get_header()` deliberately does NOT normalise the key, unlike the real
	// \WP_REST_Request. That was PickupControllerTest's explicit choice and it is
	// load-bearing: a production caller asking for a differently-cased header than the
	// browser sends must MISS here, so the test fails instead of passing by luck.
	//
	// Guarded so a real WP_REST_Request wins if one is ever present.
	if ( ! class_exists( 'WP_REST_Request', false ) ) {
		class WP_REST_Request {

			/** @var string raw request body. */
			public $body = '';

			/** @var array<string, mixed> */
			private $params;

			/** @var array<string, string> */
			private $headers;

			/**
			 * @param array<string, mixed>  $params  request params.
			 * @param array<string, string> $headers request headers, keyed exactly as
			 *                                       {@see self::get_header()} is asked for them.
			 * @param string                $body    raw request body.
			 */
			public function __construct( array $params = [], array $headers = [], string $body = '' ) {
				$this->params  = $params;
				$this->headers = $headers;
				$this->body    = $body;
			}

			/**
			 * @param string $key param name.
			 * @return mixed
			 */
			public function get_param( $key ) {
				return $this->params[ $key ] ?? null;
			}

			/** @var array<string, mixed> route (URL) params, kept apart from body params as in WP. */
			private $url_params = [];

			/**
			 * @param array<string, mixed> $params route params.
			 * @return void
			 */
			public function set_url_params( $params ) {
				$this->url_params = $params;
			}

			/**
			 * @return array<string, mixed>
			 */
			public function get_url_params() {
				return $this->url_params;
			}

			/**
			 * Whether a param was sent AT ALL, which for the tri-state args
			 * (`has_tracking`, `has_pickup_point`, `is_exported`) is a different
			 * question from what its value is: an explicit `false` must still filter,
			 * so production code asks this before reading the value. `array_key_exists`
			 * and not `isset()` for exactly that reason — a param sent as `null` is
			 * present.
			 *
			 * @param string $key param name.
			 * @return bool
			 */
			public function has_param( $key ) {
				return array_key_exists( $key, $this->params );
			}

			/**
			 * @param string $key header name, NOT normalised — see the note above.
			 * @return string|null
			 */
			public function get_header( $key ) {
				return $this->headers[ $key ] ?? null;
			}

			/** @return string */
			public function get_body() {
				return $this->body;
			}
		}
	}

	// Minimal WP_REST_Response stand-in. The public `data` / `status` properties are what the older shipping
	// tests read; the methods (`get_data()`, `get_status()`, `header()`, `get_headers()`) are what the document
	// download controller (#1134) uses. Guarded so a real class — or a sibling test's narrower stub that was
	// declared first in a single-file run — never fights this one.
	if ( ! class_exists( 'WP_REST_Response', false ) ) {
		class WP_REST_Response {

			/** @var mixed */
			public $data;

			/** @var int */
			public $status;

			/** @var array<string, string> */
			public $headers = [];

			/**
			 * @param mixed                 $data    response body.
			 * @param int                   $status  HTTP status code.
			 * @param array<string, string> $headers response headers.
			 */
			public function __construct( $data = null, int $status = 200, array $headers = [] ) {
				$this->data    = $data;
				$this->status  = $status;
				$this->headers = $headers;
			}

			/** @return mixed */
			public function get_data() {
				return $this->data;
			}

			/** @return int */
			public function get_status() {
				return $this->status;
			}

			/**
			 * @param string $key   header name.
			 * @param string $value header value.
			 * @return void
			 */
			public function header( $key, $value ) {
				$this->headers[ $key ] = $value;
			}

			/** @return array<string, string> */
			public function get_headers() {
				return $this->headers;
			}
		}
	}

	bootstrap_unit_tests();
}

function bootstrap_unit_tests(): void {
	echo "Running Unit Tests (Brain Monkey)\n";
}

function bootstrap_integration_tests(): void {
	echo "Running Integration Tests (WP_UnitTestCase)\n";

	// Prefer composer-managed wp-phpunit, fall back to wp-env container path.
	$composer_wp_phpunit = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
	$wp_tests_dir       = getenv( 'WP_TESTS_DIR' )
		?: ( is_dir( $composer_wp_phpunit ) ? $composer_wp_phpunit : '/wordpress-phpunit' );

	if ( ! file_exists( $wp_tests_dir . '/includes/functions.php' ) ) {
		echo "ERROR: WordPress test library not found at {$wp_tests_dir}\n";
		echo "Make sure wp-env is running: npx wp-env start\n";
		exit( 1 );
	}

	require_once $wp_tests_dir . '/includes/functions.php';

	// Активируем WooCommerce перед загрузкой наших тестовых плагинов.
	// Это гарантирует что WC_VERSION определена и WC классы доступны.
	tests_add_filter( 'muplugins_loaded', function() {

		// Загружаем WooCommerce.
		$wc_plugin = WP_PLUGIN_DIR . '/woocommerce.latest-stable/woocommerce.php';
		if ( ! file_exists( $wc_plugin ) ) {
			$wc_plugin = WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		}
		if ( file_exists( $wc_plugin ) ) {
			require_once $wc_plugin;

			// Simulate WooCommerce being activated so that Woodev_Helper::is_woocommerce_active()
			// returns true. In the WP test environment plugins are loaded via require_once, not
			// through WordPress activation, so active_plugins option is empty by default.
			$active_plugins = (array) get_option( 'active_plugins', [] );
			if ( ! in_array( 'woocommerce/woocommerce.php', $active_plugins, true ) ) {
				$active_plugins[] = 'woocommerce/woocommerce.php';
				update_option( 'active_plugins', $active_plugins );
			}
		}

		$fixtures_dir = dirname( __DIR__ ) . '/tests/_fixtures';

		// 1. Общий плагин — базовый функционал фреймворка.
		require_once $fixtures_dir . '/woodev-test-plugin/woodev-test-plugin.php';

		// 2. Тестовый платёжный шлюз.
		require_once $fixtures_dir . '/woodev-test-payment-gateway/woodev-test-payment-gateway.php';

		// 3. Тестовый метод доставки.
		require_once $fixtures_dir . '/woodev-test-shipping-method/woodev-test-shipping-method.php';

		// 4. Реалистичная shipping-фикстура: абстрактная база + два наследника (курьер и ПВЗ) —
		// та форма, которую примет боевой плагин (#786). До #814 она грузилась только файловым
		// require_once из юнит-теста, поэтому о ПОВЕДЕНИИ её методов нельзя было утверждать
		// ничего: юнит-сьюта не исполняет настоящий WC_Shipping_Method.
		require_once $fixtures_dir . '/woodev-realistic-shipping-plugin/woodev-realistic-shipping-plugin.php';
	} );

	// WooCommerce installs itself on `init` 5 of the FIRST request after the test library wipes the
	// database, and its `create_roles()` grants `manage_woocommerce` and the other shop caps with
	// `WP_Roles::add_cap()`, which updates the option-backed `$roles` array but not the `WP_Role`
	// objects `WP_User::get_role_caps()` reads. Without this reload a `shop_manager` user created in
	// a test has none of those caps (WP 7.2: every shop-manager REST test answered 403), while in
	// production the next request reads the roles from the database and never sees the difference.
	tests_add_filter(
		'init',
		static function (): void {
			wp_roles()->for_site();
		},
		6
	);

	require_once $wp_tests_dir . '/includes/bootstrap.php';
}
