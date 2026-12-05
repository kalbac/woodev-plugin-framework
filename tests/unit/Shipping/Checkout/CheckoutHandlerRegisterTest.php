<?php
/**
 * Tests for Checkout_Handler::register() — hook wiring, plugin_id(), config_object_suffix(),
 * and the multi-plugin native-id conflict guard.
 *
 * Covers Task 9 of the checkout-field-layer plan (2026-07-06):
 *   - register() adds all 5 expected hooks (3 checkout + wp_enqueue_scripts + rest_api_init)
 *   - plugin_id() returns the constructor's hook_prefix (or 'shipping' for empty prefix)
 *   - config_object_suffix() sanitizes the plugin id to a valid JS identifier
 *   - guard fires _doing_it_wrong when two handlers claim the same native billing_* field
 *
 * @package Woodev\Tests\Unit\Shipping\Checkout
 */

namespace Woodev\Tests\Unit\Shipping\Checkout;

use Brain\Monkey\Functions;
use Woodev\Framework\Shipping\Checkout\{Checkout_Fields, Checkout_Handler, Field, Foreign_Currency_Payments};
use Woodev\Tests\Unit\TestCase;

require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-field.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-fields.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-condition.php';
require_once dirname( __DIR__, 4 ) . '/woodev/shipping-method/checkout/class-checkout-handler.php';

/**
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::register
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::plugin_id
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::config_object_suffix
 * @covers \Woodev\Framework\Shipping\Checkout\Checkout_Handler::guard_native_field_conflicts
 */
class CheckoutHandlerRegisterTest extends TestCase {

	protected function tearDown(): void {
		Checkout_Handler::reset_native_field_registry();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// register() — hook wiring
	// -------------------------------------------------------------------------

	/**
	 * register() must wire all hooks: 2 filters (woocommerce_checkout_fields +
	 * woocommerce_states) + 10 actions (checkout_process, order_processed, the Store API
	 * order_processed, validate-before-payment and update-order-from-request callbacks, wp_enqueue_scripts,
	 * rest_api_init, the Task 12 `init` suppression check, and issue #518's
	 * `woodev_shipping_pickup_point_selected` listener, and issue #331's `woocommerce_calculated_shipping`).
	 */
	public function test_register_wires_all_nine_hooks(): void {

		Functions\expect( 'add_filter' )
			->once()
			->with( 'woocommerce_checkout_fields', \Mockery::type( 'array' ) );

		Functions\expect( 'add_filter' )
			->once()
			->with( 'woocommerce_states', \Mockery::type( 'array' ) );

		// Seventeen since #1426 added the location nonce node's `wp_footer` print (the matching fragment filter makes the other filter six, and #2238's two REST callbacks make it eight); sixteen since F1 registered the hidden-reason render hooks (+3) and #1260 added the unchosen-carrier cleaner on the classic and the Store API order hooks (+2); eleven since #332 added `woocommerce_customer_save_address`; ten since #331 added `woocommerce_calculated_shipping`; nine since #966 added the Store API pickup-required validation on both hooks (seven since #964
		// added the Store API order-processed callback, six before, since issue #518 added
		// `woodev_shipping_pickup_point_selected`).
		Functions\expect( 'add_action' )
			->times( 17 )
			->withAnyArgs();

		$fields  = Checkout_Fields::from_array( [] );
		$handler = new Checkout_Handler( $fields, 'carrier' );
		$handler->register();
	}

	/**
	 * register() wires the Task 12 WC-address-provider suppression check onto
	 * `init` at priority 21 — strictly after the Location Provider Registry's
	 * own `init:20` collection ({@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::collect()}),
	 * so the provider list/countries are already populated when it runs.
	 */
	public function test_register_hooks_init_for_wc_address_provider_suppression(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'init', \Mockery::type( 'array' ), 21 );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * register() lets gateway coordination learn which existing order a Store API request pays (#2238).
	 */
	public function test_register_follows_the_rest_request_for_gateway_coordination(): void {

		$registered = [];
		Functions\when( 'add_filter' )->alias(
			static function ( string $hook, $callback = null ) use ( &$registered ): void {
				$registered[ $hook ] = $callback;
			}
		);
		Functions\when( 'add_action' )->justReturn( true );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();

		$this->assertSame( [ Foreign_Currency_Payments::class, 'enter_rest_request' ], $registered['rest_request_before_callbacks'] );
		$this->assertSame( [ Foreign_Currency_Payments::class, 'leave_rest_request' ], $registered['rest_request_after_callbacks'] );
	}

	/**
	 * register() wires woocommerce_after_checkout_validation action.
	 */
	public function test_register_hooks_checkout_process(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'woocommerce_after_checkout_validation', \Mockery::type( 'array' ) );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * Hidden-reason render hooks are installed during plugin boot, before any rate calculation can occur.
	 */
	public function test_register_eagerly_installs_hidden_reason_checkout_hooks(): void {
		$registered = [];
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->alias(
			static function ( string $hook ) use ( &$registered ): void {
				$registered[] = $hook;
			}
		);

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();

		$this->assertContains( 'woocommerce_review_order_after_shipping', $registered );
		$this->assertContains( 'woocommerce_blocks_loaded', $registered );
		$this->assertContains( 'wp_enqueue_scripts', $registered );
	}

	/**
	 * Issue #966: the block checkout's pickup-required refusal rides
	 * `woocommerce_checkout_validate_order_before_payment` (the Store API's own "final
	 * validation before payment" hook, WooCommerce 9.9.0+, `$order` + `$errors`) — and it must
	 * ask for both arguments.
	 */
	public function test_register_hooks_the_store_api_pickup_required_validation(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'woocommerce_checkout_validate_order_before_payment', \Mockery::type( 'array' ), 10, 2 );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * Issue #966, WooCommerce 7.0–9.8: the validate-before-payment hook does not exist there,
	 * so the same refusal also rides `woocommerce_store_api_checkout_update_order_from_request`
	 * (every supported version) — and must ask for both arguments, `$order` and `$request`, the
	 * request being how a draft `PUT` is told from the checkout `POST`.
	 */
	public function test_register_hooks_the_store_api_update_order_from_request_fallback(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'woocommerce_store_api_checkout_update_order_from_request', \Mockery::type( 'array' ), 10, 2 );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * Issue #518: a confirmed pickup point promotes an implicit locality, so the
	 * checkout's address lock stops holding a field the customer's point address
	 * is about to be written into.
	 *
	 * The listener lives here rather than in the pickup controller so the location
	 * layer stays the only writer of its own record.
	 */
	public function test_register_hooks_the_pickup_point_selected_listener(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'woodev_shipping_pickup_point_selected', \Mockery::type( 'array' ) );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * The #518 critic pass, MINOR: the wiring test above accepts ANY array
	 * callback, so wiring the right hook to a wrong or empty method would pass
	 * it. That is the "a test which prepares its own precondition does not test
	 * the producer" trap — pin the CALLBACK and what it does, not just the hook
	 * name.
	 *
	 * Asserts the registered callback is this exact method, and that calling it
	 * promotes the customer's record.
	 */
	public function test_the_registered_callback_is_the_one_that_promotes_the_record(): void {

		Functions\when( 'add_filter' )->justReturn( true );

		$registered = [];

		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback = null ) use ( &$registered ) {
				$registered[ $hook ] = $callback;

				return true;
			}
		);

		$service = \Mockery::mock( \Woodev\Framework\Shipping\Location\Location_Service::class );
		$service->shouldReceive( 'promote_customer_record_to_explicit' )
			->once()
			->andReturn( true );

		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier', $service );
		$handler->register();

		$this->assertArrayHasKey( 'woodev_shipping_pickup_point_selected', $registered );
		$this->assertSame(
			[ $handler, 'handle_pickup_point_selected' ],
			$registered['woodev_shipping_pickup_point_selected'],
			'the hook must carry THIS method — a right hook on a wrong method is the defect this catches'
		);

		// Fire it exactly as the pickup controller's do_action() would. The
		// Mockery `once()` expectation above is the assertion.
		call_user_func( $registered['woodev_shipping_pickup_point_selected'] );
	}

	/**
	 * register() wires woocommerce_checkout_order_processed action.
	 */
	public function test_register_hooks_checkout_order_processed(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'woocommerce_checkout_order_processed', \Mockery::type( 'array' ), 10, 3 );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * #964: register() wires the block checkout's `woocommerce_store_api_checkout_order_processed`
	 * to THIS handler's Store API method (priority 10 — before the pickup handler's 20 — and one
	 * argument, the order, exactly what that hook passes).
	 */
	public function test_register_hooks_the_store_api_order_processed_callback(): void {

		Functions\when( 'add_filter' )->justReturn( true );

		$registered = [];

		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback = null, $priority = 10, $accepted_args = 1 ) use ( &$registered ) {
				$registered[ $hook ][ $priority ] = [ $callback, $priority, $accepted_args ];

				return true;
			}
		);

		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' );
		$handler->register();

		$this->assertSame(
			[ [ $handler, 'handle_store_api_order_processed' ], 10, 1 ],
			$registered['woocommerce_store_api_checkout_order_processed'][10] ?? null
		);
	}

	/**
	 * #1260: register() wires the unchosen-carrier cleaner LAST (priority 999) on both order hooks —
	 * as a static callback, so N carrier plugins collapse into one registration.
	 */
	public function test_register_hooks_the_unchosen_carrier_cleaner_last_on_both_order_hooks(): void {

		Functions\when( 'add_filter' )->justReturn( true );

		$registered = [];

		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback = null, $priority = 10, $accepted_args = 1 ) use ( &$registered ) {
				$registered[ $hook ][ $priority ] = [ $callback, $accepted_args ];

				return true;
			}
		);

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();

		$cleaner = \Woodev\Framework\Shipping\Order\Unchosen_Carrier_Cleaner::class;

		$this->assertSame(
			[ [ $cleaner, 'handle_checkout_order_processed' ], 3 ],
			$registered['woocommerce_checkout_order_processed'][999] ?? null
		);
		$this->assertSame(
			[ [ $cleaner, 'handle_store_api_order_processed' ], 1 ],
			$registered['woocommerce_store_api_checkout_order_processed'][999] ?? null
		);
	}

	/**
	 * register() wires wp_enqueue_scripts action.
	 */
	public function test_register_hooks_wp_enqueue_scripts(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'wp_enqueue_scripts', \Mockery::type( 'array' ) );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	/**
	 * register() wires rest_api_init action.
	 */
	public function test_register_hooks_rest_api_init(): void {

		Functions\expect( 'add_filter' )->times( 8 )->withAnyArgs();
		Functions\expect( 'add_action' )
			->atLeast()->once()
			->with( 'rest_api_init', \Mockery::type( 'array' ) );

		( new Checkout_Handler( Checkout_Fields::from_array( [] ), 'carrier' ) )->register();
	}

	// -------------------------------------------------------------------------
	// plugin_id()
	// -------------------------------------------------------------------------

	public function test_plugin_id_returns_hook_prefix(): void {
		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ), 'my_carrier' );
		$this->assertSame( 'my_carrier', $handler->plugin_id() );
	}

	public function test_plugin_id_falls_back_to_shipping_when_prefix_empty(): void {
		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ) );
		$this->assertSame( 'shipping', $handler->plugin_id() );
	}

	// -------------------------------------------------------------------------
	// config_object_suffix()
	// -------------------------------------------------------------------------

	public function test_config_object_suffix_is_alphanumeric_with_underscores(): void {
		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ), 'my-carrier.plugin' );
		// Hyphens and dots replaced with underscores, plus the disambiguator every REWRITTEN
		// id now carries — see test_two_plugin_ids_that_differ_only_in_punctuation_do_not_collide().
		$this->assertStringStartsWith( 'my_carrier_plugin_', $handler->config_object_suffix() );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_]+$/', $handler->config_object_suffix() );
	}

	public function test_config_object_suffix_keeps_valid_identifier_unchanged(): void {
		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ), 'wc_carrier_2' );
		$this->assertSame( 'wc_carrier_2', $handler->config_object_suffix() );
	}

	public function test_config_object_suffix_for_empty_prefix_is_shipping(): void {
		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ) );
		$this->assertSame( 'shipping', $handler->config_object_suffix() );
	}

	/**
	 * @dataProvider provide_colliding_plugin_ids
	 *
	 * @param string $first  one plugin id.
	 * @param string $second another plugin id that used to sanitise to the same suffix.
	 */
	public function test_two_plugin_ids_that_differ_only_in_punctuation_do_not_collide(
		string $first,
		string $second
	): void {
		// REGRESSION (issue #142): `preg_replace( '/[^a-z0-9_]/i', '_' )` mapped `carrier-a`,
		// `carrier_a` and `carrier.a` onto one JS config global name, so two shipping plugins
		// with near-identical ids on one checkout page silently overwrote each other's field
		// descriptors and REST endpoint. The same defect, same line, in Pickup_Handler.
		$this->assertNotSame(
			( new Checkout_Handler( Checkout_Fields::from_array( [] ), $first ) )->config_object_suffix(),
			( new Checkout_Handler( Checkout_Fields::from_array( [] ), $second ) )->config_object_suffix()
		);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provide_colliding_plugin_ids(): array {
		return [
			'hyphen vs underscore' => [ 'carrier-a', 'carrier_a' ],
			'dot vs underscore'    => [ 'carrier.a', 'carrier_a' ],
			'dot vs hyphen'        => [ 'carrier.a', 'carrier-a' ],
		];
	}

	public function test_a_rewritten_config_object_suffix_is_still_a_valid_js_identifier(): void {
		$handler = new Checkout_Handler( Checkout_Fields::from_array( [] ), 'my carrier plugin!' );

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_]+$/', $handler->config_object_suffix() );
	}

	// -------------------------------------------------------------------------
	// Native-id conflict guard
	// -------------------------------------------------------------------------

	/**
	 * When two handlers register the same billing_* field, the second call
	 * to register() must fire _doing_it_wrong.
	 */
	public function test_guard_fires_doing_it_wrong_on_native_field_conflict(): void {

		Functions\expect( 'add_filter' )->times( 16 )->withAnyArgs();
		Functions\expect( 'add_action' )->times( 34 )->withAnyArgs();
		Functions\expect( '_doing_it_wrong' )
			->once()
			->with(
				\Mockery::type( 'string' ),
				\Mockery::pattern( "/billing_city.*more than one shipping plugin/" ),
				'2.0.2'
			);

		$field = Field::create( 'billing_city' )->set_type( 'text' )->set_section( 'billing' )->to_array();

		( new Checkout_Handler( Checkout_Fields::from_array( [ $field ] ), 'plugin_a' ) )->register();
		( new Checkout_Handler( Checkout_Fields::from_array( [ $field ] ), 'plugin_b' ) )->register();
	}

	/**
	 * The same handler registering the same native field twice (e.g. if register()
	 * is accidentally called twice) must NOT fire _doing_it_wrong — it is the same
	 * plugin_id, so there is no conflict.
	 */
	public function test_guard_does_not_fire_for_same_plugin_id(): void {

		Functions\expect( 'add_filter' )->times( 16 )->withAnyArgs();
		Functions\expect( 'add_action' )->times( 34 )->withAnyArgs();
		Functions\expect( '_doing_it_wrong' )->never();

		$field   = Field::create( 'billing_city' )->set_type( 'text' )->set_section( 'billing' )->to_array();
		$fields  = Checkout_Fields::from_array( [ $field ] );
		$handler = new Checkout_Handler( $fields, 'plugin_a' );

		$handler->register();
		$handler->register();
	}

	/**
	 * Non-native field ids (e.g. carrier_pvz) must NOT trigger the conflict guard
	 * even when two plugins both register it.
	 */
	public function test_guard_ignores_non_native_fields(): void {

		Functions\expect( 'add_filter' )->times( 16 )->withAnyArgs();
		Functions\expect( 'add_action' )->times( 34 )->withAnyArgs();
		Functions\expect( '_doing_it_wrong' )->never();

		$field = Field::create( 'carrier_pvz' )->set_type( 'hidden' )->set_section( 'order' )->to_array();

		( new Checkout_Handler( Checkout_Fields::from_array( [ $field ] ), 'plugin_a' ) )->register();
		( new Checkout_Handler( Checkout_Fields::from_array( [ $field ] ), 'plugin_b' ) )->register();
	}

	/**
	 * Registers one handler per entry of `$plugins` (plugin id => list of Field defs) with the
	 * hook plumbing stubbed, so a test only has to state who claims what.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $plugins
	 */
	private function register_plugins( array $plugins ): void {
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'wc_ship_to_billing_address_only' )->justReturn( false );

		foreach ( $plugins as $plugin_id => $fields ) {
			( new Checkout_Handler( Checkout_Fields::from_array( $fields ), $plugin_id ) )->register();
		}
	}

	/**
	 * The v2 release scenario (#1179): several carrier plugins each declare the SAME
	 * Location-Provider levels. The location layer owns those native ids, so N carriers on
	 * one site is the supported normal case, not a conflict.
	 */
	public function test_guard_stays_silent_when_carriers_share_the_same_location_levels(): void {

		Functions\expect( '_doing_it_wrong' )->never();

		$levels = static fn(): array => [
			Field::create( 'shipping_state' )->set_type( 'text' )->source_location( 'region' )->to_array(),
			Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array(),
			Field::create( 'shipping_address_1' )->set_type( 'text' )->source_location( 'address' )->to_array(),
		];

		$this->register_plugins( [
			'carrier_a' => $levels(),
			'carrier_b' => $levels(),
			'carrier_c' => $levels(),
			'carrier_d' => $levels(),
		] );
	}

	/**
	 * A direct takeover of a native id against another plugin's location field IS contested:
	 * one plugin renders its own control, the other attaches the location cascade.
	 */
	public function test_guard_fires_when_a_direct_declaration_meets_a_location_field(): void {

		Functions\expect( '_doing_it_wrong' )
			->once()
			->with( \Mockery::type( 'string' ), \Mockery::pattern( '/billing_city/' ), '2.0.2' );

		$this->register_plugins( [
			'carrier_a' => [ Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array() ],
			'carrier_b' => [ Field::create( 'billing_city' )->set_type( 'text' )->set_section( 'billing' )->to_array() ],
		] );
	}

	/**
	 * Two different location levels on one native id cannot both be right.
	 */
	public function test_guard_fires_when_two_plugins_put_different_location_levels_on_one_id(): void {

		Functions\expect( '_doing_it_wrong' )
			->times( 2 )
			->with( \Mockery::type( 'string' ), \Mockery::pattern( '/(billing|shipping)_city/' ), '2.0.2' );

		$this->register_plugins( [
			'carrier_a' => [ Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array() ],
			'carrier_b' => [ Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'region' )->to_array() ],
		] );
	}

	/**
	 * The registry keeps EVERY plugin's claim: a third plugin's direct declaration is checked
	 * against the location claims of both earlier ones, not only the last registrant's.
	 */
	public function test_guard_checks_a_late_direct_declaration_against_every_earlier_claim(): void {

		Functions\expect( '_doing_it_wrong' )
			->once()
			->with( \Mockery::type( 'string' ), \Mockery::pattern( '/billing_city/' ), '2.0.2' );

		$location = [ Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array() ];

		$this->register_plugins( [
			'carrier_a' => $location,
			'carrier_b' => $location,
			'carrier_c' => [ Field::create( 'billing_city' )->set_type( 'text' )->set_section( 'billing' )->to_array() ],
		] );
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public static function registration_order_provider(): array {
		return [
			'full carrier first'    => [ true ],
			'partial carrier first' => [ false ],
		];
	}

	/**
	 * Issue #1187: carrier A (region + settlement + address) next to carrier B (region +
	 * settlement) is the supported multi-carrier case, in EITHER registration order. The classic
	 * checkout folds both declarations into one cascade (`location-cascade.js`, SHARED CASCADE)
	 * and the block checkout renders one fleet-wide chooser, so the overlapping ids carrying the
	 * SAME level is all the guard needs — the rest of each plugin's level set is not a conflict.
	 *
	 * @dataProvider registration_order_provider
	 */
	public function test_guard_stays_silent_when_the_location_level_sets_differ_in_either_order( bool $full_first ): void {

		Functions\expect( '_doing_it_wrong' )->never();

		$full    = [
			Field::create( 'shipping_state' )->set_type( 'text' )->source_location( 'region' )->to_array(),
			Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array(),
			Field::create( 'shipping_address_1' )->set_type( 'text' )->source_location( 'address' )->to_array(),
		];
		$partial = array_slice( $full, 0, 2 );

		$this->register_plugins(
			$full_first
				? [ 'carrier_full' => $full, 'carrier_partial' => $partial ]
				: [ 'carrier_partial' => $partial, 'carrier_full' => $full ]
		);
	}

	/**
	 * Issue #1187: two level sets that overlap without one containing the other — A (region +
	 * settlement), B (settlement + address) — share one id at the same level and are one chain
	 * client-side, so nothing is reported either.
	 */
	public function test_guard_stays_silent_when_the_level_sets_overlap_without_containment(): void {

		Functions\expect( '_doing_it_wrong' )->never();

		$this->register_plugins( [
			'carrier_upper' => [
				Field::create( 'shipping_state' )->set_type( 'text' )->source_location( 'region' )->to_array(),
				Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array(),
			],
			'carrier_lower' => [
				Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array(),
				Field::create( 'shipping_address_1' )->set_type( 'text' )->source_location( 'address' )->to_array(),
			],
		] );
	}

	/**
	 * Issue #1187 narrows the exemption to the LEVEL on the shared id, nothing wider: a plugin
	 * putting a different level on an id another plugin already claims is still reported, even
	 * when the rest of its declaration matches the other plugin's exactly.
	 */
	public function test_guard_still_fires_when_a_shared_id_carries_a_different_level_inside_matching_sets(): void {

		Functions\expect( '_doing_it_wrong' )
			->times( 2 )
			->with( \Mockery::type( 'string' ), \Mockery::pattern( '/(billing|shipping)_city/' ), '2.0.2' );

		$this->register_plugins( [
			'carrier_a' => [
				Field::create( 'shipping_state' )->set_type( 'text' )->source_location( 'region' )->to_array(),
				Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'settlement' )->to_array(),
			],
			'carrier_b' => [
				Field::create( 'shipping_state' )->set_type( 'text' )->source_location( 'region' )->to_array(),
				Field::create( 'shipping_city' )->set_type( 'text' )->source_location( 'address' )->to_array(),
			],
		] );
	}
}
