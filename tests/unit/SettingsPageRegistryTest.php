<?php
namespace Woodev\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Settings\{Settings_Group, Settings_Page_Registry, Settings_Provider, Settings_Section, Settings_Table};
use Woodev\Framework\Shipping\Settings\{Shipping_Tool, Tool_Result};

require_once dirname( __DIR__, 2 ) . '/woodev/settings-api/class-connection-result.php';

// #566: this file USES Shipping_Tool and Tool_Result but used to rely on another test file
// having loaded them first. `phpunit.xml` sets executionOrder="depends,defects", so that
// order is not fixed — the full run passed by luck and `phpunit tests/unit/SettingsPageRegistryTest.php`
// alone failed. Required explicitly, exactly as SettingsRestControllerTest already does.
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-shipping-tool.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-tool-result.php';

class SettingsPageRegistryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_kses_post' )->returnArg();
	}

	// ----- capability resolution (4 rules) -----

	public function test_capability_defaults_to_manage_options(): void {
		$this->assertSame( 'manage_options', Settings_Page_Registry::resolve_capability( null, false ) );
	}

	public function test_capability_flips_to_manage_woocommerce_for_wc_plugin(): void {
		$this->assertSame( 'manage_woocommerce', Settings_Page_Registry::resolve_capability( null, true ) );
	}

	public function test_explicit_capability_overrides_both(): void {
		$this->assertSame( 'edit_shop_orders', Settings_Page_Registry::resolve_capability( 'edit_shop_orders', true ) );
		$this->assertSame( 'edit_shop_orders', Settings_Page_Registry::resolve_capability( 'edit_shop_orders', false ) );
	}

	// ----- page capability = broadest reach -----

	public function test_page_capability_prefers_manage_woocommerce_reach(): void {
		$this->assertSame( 'manage_woocommerce', Settings_Page_Registry::resolve_page_capability( [ 'manage_options', 'manage_woocommerce' ] ) );
	}

	public function test_page_capability_all_neutral_is_manage_options(): void {
		$this->assertSame( 'manage_options', Settings_Page_Registry::resolve_page_capability( [ 'manage_options', 'manage_options' ] ) );
	}

	public function test_page_capability_empty_defaults_to_manage_options(): void {
		$this->assertSame( 'manage_options', Settings_Page_Registry::resolve_page_capability( [] ) );
	}

	// ----- tab aggregation -----

	private function provider( string $id, string $label, ?string $cap = null, string $description = '' ): Settings_Provider {
		$setting = Mockery::mock();
		$setting->shouldReceive( 'get_id' )->andReturn( 'api_key' );
		$setting->shouldReceive( 'get_type' )->andReturn( 'string' );
		$setting->shouldReceive( 'get_name' )->andReturn( 'Ключ' );
		$setting->shouldReceive( 'get_options' )->andReturn( [] );
		$setting->shouldReceive( 'is_is_multi' )->andReturn( false );
		$setting->shouldReceive( 'get_description' )->andReturn( '' );
		$setting->shouldReceive( 'get_control' )->andReturn( null );
		$setting->shouldReceive( 'is_sensitive' )->andReturn( false );
		$setting->shouldReceive( 'get_constant_name' )->andReturn( null );
		$setting->shouldReceive( 'is_required' )->andReturn( false );
		$setting->shouldReceive( 'get_validate' )->andReturn( null );
		$setting->shouldReceive( 'get_show_if_conditions' )->andReturn( [] );
		$setting->shouldReceive( 'get_disabled_if_conditions' )->andReturn( [] );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'get_id' )->andReturn( $id );
		$handler->shouldReceive( 'get_settings' )->andReturn( [ 'api_key' => $setting ] );
		$handler->shouldReceive( 'get_value' )->andReturn( 'v' );
		$handler->shouldReceive( 'get_display_value' )->andReturn( 'v' );

		return Settings_Provider::create(
			$id,
			$label,
			$handler,
			[ Settings_Section::create( 'general', 'Общие', [ 'api_key' ], $description ) ],
			null === $cap ? [] : [ 'capability' => $cap ]
		);
	}

	public function test_build_sections_sanitizes_section_description_with_wp_kses_post(): void {
		$description = '<a href="https://example.com">help</a><script>alert(1)</script>';
		Functions\when( 'wp_kses_post' )->alias(
			static function ( string $html ): string {
				return preg_replace( '/<script>.*?<\/script>/s', '', $html );
			}
		);

		$tabs = Settings_Page_Registry::instance()->build_tabs(
			[ [ 'provider' => $this->provider( 'safe', 'Safe', null, $description ), 'is_woocommerce' => false ] ],
			static function (): bool { return true; }
		);

		$this->assertSame( '<a href="https://example.com">help</a>', $tabs[0]['sections'][0]['description'] );
	}

	public function test_build_tabs_dedupes_by_id_keeping_first_and_preserves_order(): void {
		// #1014: the duplicate is still dropped, but no longer silently.
		Functions\expect( '_doing_it_wrong' )->once();

		$registry = Settings_Page_Registry::instance();

		$tabs = $registry->build_tabs(
			[
				[ 'provider' => $this->provider( 'b', 'B' ), 'is_woocommerce' => false ],
				[ 'provider' => $this->provider( 'a', 'A' ), 'is_woocommerce' => true ],
				[ 'provider' => $this->provider( 'b', 'B-dup' ), 'is_woocommerce' => false ],
			],
			static function (): bool {
				return true; // current_user_can stub: sees everything.
			}
		);

		$ids = array_column( $tabs, 'id' );
		$this->assertSame( [ 'b', 'a' ], $ids );
		$this->assertSame( 'B', $tabs[0]['label'] );
		$this->assertSame( 'manage_woocommerce', $tabs[1]['capability'] );
	}

	public function test_build_tabs_preserves_multiple_sections_in_order(): void {
		$setting = Mockery::mock();
		$setting->shouldReceive( 'get_id' )->andReturn( 'api_key' );
		$setting->shouldReceive( 'get_type' )->andReturn( 'string' );
		$setting->shouldReceive( 'get_name' )->andReturn( 'Ключ' );
		$setting->shouldReceive( 'get_options' )->andReturn( [] );
		$setting->shouldReceive( 'is_is_multi' )->andReturn( false );
		$setting->shouldReceive( 'get_description' )->andReturn( '' );
		$setting->shouldReceive( 'get_control' )->andReturn( null );
		$setting->shouldReceive( 'is_sensitive' )->andReturn( false );
		$setting->shouldReceive( 'get_constant_name' )->andReturn( null );
		$setting->shouldReceive( 'is_required' )->andReturn( false );
		$setting->shouldReceive( 'get_validate' )->andReturn( null );
		$setting->shouldReceive( 'get_show_if_conditions' )->andReturn( [] );
		$setting->shouldReceive( 'get_disabled_if_conditions' )->andReturn( [] );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'get_id' )->andReturn( 'cdek' );
		$handler->shouldReceive( 'get_settings' )->andReturn( [ 'api_key' => $setting ] );
		$handler->shouldReceive( 'get_value' )->andReturn( 'v' );
		$handler->shouldReceive( 'get_display_value' )->andReturn( 'v' );

		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$handler,
			[
				Settings_Section::create( 'general', 'Общие', [ 'api_key' ] ),
				Settings_Section::create( 'advanced', 'Дополнительно', [ 'api_key' ] ),
			]
		);

		$tabs = Settings_Page_Registry::instance()->build_tabs(
			[ [ 'provider' => $provider, 'is_woocommerce' => false ] ],
			static function (): bool {
				return true;
			}
		);

		$this->assertCount( 2, $tabs[0]['sections'] );
		$this->assertSame( [ 'general', 'advanced' ], array_column( $tabs[0]['sections'], 'id' ) );
	}

	public function test_a_tab_carries_its_description_only_when_it_has_one(): void {
		$handler = $this->make_connection_handler();
		$section = [ Settings_Section::create( 'general', 'Общие', [ 'api_key' ] ) ];
		$plain   = Settings_Provider::create( 'plain', 'Обычная', $handler, $section );
		$told    = Settings_Provider::create( 'told', 'С описанием', $handler, $section, [ 'description' => 'Для чего эта вкладка.' ] );
		$allow   = static function (): bool {
			return true;
		};

		$tabs = Settings_Page_Registry::instance()->build_tabs(
			[
				[ 'provider' => $plain, 'is_woocommerce' => false ],
				[ 'provider' => $told, 'is_woocommerce' => false ],
			],
			$allow
		);

		$this->assertArrayNotHasKey( 'description', $tabs[0], 'the schema of a tab without one is unchanged' );
		$this->assertSame( 'Для чего эта вкладка.', $tabs[1]['description'] );
	}

	public function test_build_tabs_omits_tabs_the_user_cannot_access(): void {
		$registry = Settings_Page_Registry::instance();

		$tabs = $registry->build_tabs(
			[
				[ 'provider' => $this->provider( 'wc', 'WC', 'manage_woocommerce' ), 'is_woocommerce' => true ],
				[ 'provider' => $this->provider( 'admin', 'Admin', 'manage_options' ), 'is_woocommerce' => false ],
			],
			static function ( string $cap ): bool {
				return 'manage_woocommerce' === $cap; // shop manager.
			}
		);

		$this->assertSame( [ 'wc' ], array_column( $tabs, 'id' ) );
		$this->assertArrayHasKey( 'sections', $tabs[0] );
		$this->assertSame( 'general', $tabs[0]['sections'][0]['id'] );
		$this->assertArrayHasKey( 'api_key', $tabs[0]['sections'][0]['fields'] );
	}

	// ----- connection metadata + status (build_sections) -----

	public function test_build_sections_marks_connection_and_action_label(): void {
		$handler  = $this->make_connection_handler();
		$provider = Settings_Provider::create(
			'carrier',
			'Перевозчик',
			$handler,
			[ Settings_Section::create_connection( 'api', 'Подключение', [ 'token' ], 'Проверить', '' ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertTrue( $sections[0]['is_connection'] );
		$this->assertSame( 'Проверить', $sections[0]['action_label'] );
		$this->assertTrue( $sections[0]['supports_test'] );
	}

	public function test_build_sections_marks_tools_and_serializes_descriptors_without_callback(): void {
		$handler  = $this->make_connection_handler();
		$tool     = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static fn( array $args ): Tool_Result => Tool_Result::success()
		);
		$provider = Settings_Provider::create(
			'shipping',
			'Доставка',
			$handler,
			[ Settings_Section::create_tools( 'tools', 'Инструменты', [ $tool ] ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertTrue( $sections[0]['is_tools'] );
		$this->assertSame( [ [
			'id'          => 'sweep',
			'name'        => 'Проверить',
			'desc'        => '',
			'button'      => 'Проверить',
			'disabled'    => false,
			'status_text' => '',
		] ], $sections[0]['tools'] );
		$this->assertArrayNotHasKey( 'callback', $sections[0]['tools'][0] );
	}

	public function test_build_sections_non_tools_section_omits_tools_key(): void {
		$handler  = $this->make_connection_handler();
		$provider = Settings_Provider::create(
			'shipping',
			'Доставка',
			$handler,
			[ Settings_Section::create( 'general', 'Общие', [ 'token' ] ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertArrayNotHasKey( 'is_tools', $sections[0] );
		$this->assertArrayNotHasKey( 'tools', $sections[0] );
	}

	/**
	 * m3, moved to its final home in #514 m6: the direct-construction door guards the same
	 * way the FILTER_TOOLS filter door does (Shipping_Tools_Registry::collect()) — a
	 * non-conforming entry is rejected and logged, the rest of the list still registers,
	 * rather than a page-wide fatal on `$tool->to_array()`.
	 *
	 * The rejection now happens inside Settings_Section::create_tools() rather than in this
	 * loop, so this test pins the END-TO-END consequence: whatever a caller passes, what
	 * build_sections() emits carries only conforming tools. The gate's own behaviour is
	 * pinned at its own door in SettingsSectionTest.
	 */
	public function test_build_sections_rejects_a_non_conforming_tool_entry(): void {
		// Raised by create_tools() below, not by build_sections() — the point of the move.
		Functions\expect( '_doing_it_wrong' )->once();

		$handler   = $this->make_connection_handler();
		$conforming = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static fn( array $args ): Tool_Result => Tool_Result::success()
		);
		$provider = Settings_Provider::create(
			'shipping',
			'Доставка',
			$handler,
			[ Settings_Section::create_tools( 'tools', 'Инструменты', [ $conforming, 'not-a-tool' ] ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertCount( 1, $sections[0]['tools'] );
		$this->assertSame( 'sweep', $sections[0]['tools'][0]['id'] );
	}

	/**
	 * #514 m6, critic round 2 — the END-TO-END half the section-level tests could not prove.
	 *
	 * `build_sections()` dereferences `$tool->to_array()` with no guard of its own, so its
	 * safety is entirely borrowed from the two accessors above it. This drives a REAL
	 * `Settings_Provider` carrying a duck-typed section (built through the public `create()`,
	 * no reflection) all the way through, which is the exact shape that fatalled with
	 * `Call to a member function to_array() on string` before `get_sections()` filtered.
	 */
	public function test_build_sections_survives_a_provider_carrying_a_duck_typed_section(): void {
		$handler  = $this->make_connection_handler();
		$real     = Settings_Section::create( 'general', 'Общие', [ 'token' ] );
		$provider = Settings_Provider::create(
			'shipping',
			'Доставка',
			$handler,
			[
				$real,
				new class() {
					public function is_tools(): bool {
						return true;
					}

					public function is_connection(): bool {
						return false;
					}

					public function get_tools(): array {
						return [ 'not-a-tool' ];
					}

					public function get_id(): string {
						return 'tools';
					}

					public function get_label(): string {
						return 'Инструменты';
					}

					public function get_description(): string {
						return '';
					}

					public function get_setting_ids(): array {
						return [];
					}
				},
			]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		// The impostor never reaches this loop at all, so nothing here can dereference it.
		$this->assertCount( 1, $sections );
		$this->assertSame( 'general', $sections[0]['id'] );
	}

	/**
	 * A section that declares NO setting ids (a deliberate empty stub, or a
	 * connection-only block) must render no fields at all. get_settings( [] )
	 * means "all settings" for a caller that wants the whole handler — but a
	 * section's own declared id list is never that caller; an empty
	 * declaration means zero fields, not every field of the handler.
	 */
	public function test_build_sections_empty_declared_ids_yields_no_fields(): void {
		$handler  = $this->make_connection_handler();
		$provider = Settings_Provider::create(
			'carrier',
			'Перевозчик',
			$handler,
			[ Settings_Section::create_connection( 'widget', 'Виджет ЛК', [], 'Подключить', '' ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertSame( [], $sections[0]['fields'], 'a section declaring no setting ids must render no fields' );
	}

	/**
	 * A section that declares a subset of the handler's setting ids must
	 * render exactly that subset — no more, no less.
	 */
	public function test_build_sections_declared_subset_yields_exact_subset(): void {
		$handler = Mockery::mock( '\Woodev_Settings_Connection_Test' );
		$handler->shouldReceive( 'get_id' )->andReturn( 'carrier' );
		$handler->shouldReceive( 'get_settings' )->with( [ 'token' ] )->andReturn( [ 'token' => $this->token_setting() ] );
		$handler->shouldReceive( 'get_value' )->andReturn( '' );
		$handler->shouldReceive( 'get_display_value' )->andReturn( '' );

		$provider = Settings_Provider::create(
			'carrier',
			'Перевозчик',
			$handler,
			[ Settings_Section::create_connection( 'api', 'Подключение', [ 'token' ], 'Проверить', '' ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertSame( [ 'token' ], array_keys( $sections[0]['fields'] ), 'a section declaring a subset must render exactly that subset' );
	}

	public function test_build_sections_includes_status_when_handler_provides_one(): void {
		$handler  = $this->make_connection_handler_with_status();
		$provider = Settings_Provider::create(
			'carrier',
			'Перевозчик',
			$handler,
			[ Settings_Section::create_connection( 'api', 'Подключение', [ 'token' ], 'Проверить', '' ) ]
		);

		$registry = Settings_Page_Registry::instance();
		$sections = $this->call_private( $registry, 'build_sections', [ $provider ] );

		$this->assertSame( [ 'success' => true, 'message' => 'Подключено' ], $sections[0]['status'] );
	}

	/**
	 * Builds a minimal `token` setting mock that Field_Schema::from_handler accepts.
	 */
	private function token_setting() {
		$setting = Mockery::mock();
		$setting->shouldReceive( 'get_id' )->andReturn( 'token' );
		$setting->shouldReceive( 'get_type' )->andReturn( 'string' );
		$setting->shouldReceive( 'get_name' )->andReturn( 'Токен' );
		$setting->shouldReceive( 'get_options' )->andReturn( [] );
		$setting->shouldReceive( 'is_is_multi' )->andReturn( false );
		$setting->shouldReceive( 'get_description' )->andReturn( '' );
		$setting->shouldReceive( 'get_control' )->andReturn( null );
		$setting->shouldReceive( 'is_sensitive' )->andReturn( false );
		$setting->shouldReceive( 'get_constant_name' )->andReturn( null );
		$setting->shouldReceive( 'is_required' )->andReturn( false );
		$setting->shouldReceive( 'get_validate' )->andReturn( null );
		$setting->shouldReceive( 'get_show_if_conditions' )->andReturn( [] );
		$setting->shouldReceive( 'get_disabled_if_conditions' )->andReturn( [] );

		return $setting;
	}

	/**
	 * Handler that implements only the connection-test seam.
	 */
	private function make_connection_handler() {
		$handler = Mockery::mock( '\Woodev_Settings_Connection_Test' );
		$handler->shouldReceive( 'get_id' )->andReturn( 'carrier' );
		$handler->shouldReceive( 'get_settings' )->andReturn( [ 'token' => $this->token_setting() ] );
		$handler->shouldReceive( 'get_value' )->andReturn( '' );
		$handler->shouldReceive( 'get_display_value' )->andReturn( '' );

		return $handler;
	}

	/**
	 * Handler that also implements the optional connection-status seam.
	 */
	private function make_connection_handler_with_status() {
		$handler = Mockery::mock( '\Woodev_Settings_Connection_Test, \Woodev_Settings_Connection_Status' );
		$handler->shouldReceive( 'get_id' )->andReturn( 'carrier' );
		$handler->shouldReceive( 'get_settings' )->andReturn( [ 'token' => $this->token_setting() ] );
		$handler->shouldReceive( 'get_value' )->andReturn( '' );
		$handler->shouldReceive( 'get_display_value' )->andReturn( '' );
		$handler->shouldReceive( 'get_connection_status' )->andReturn( \Woodev_Connection_Result::success( 'Подключено' ) );

		return $handler;
	}

	/**
	 * Invokes a private/protected method via reflection.
	 *
	 * @param object  $object target instance.
	 * @param string  $method method name.
	 * @param mixed[] $args   positional arguments.
	 * @return mixed
	 */
	private function call_private( object $object, string $method, array $args = [] ) {
		$ref = new \ReflectionMethod( $object, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}

		return $ref->invokeArgs( $object, $args );
	}
	// -----------------------------------------------------------------------
	// Issue #396 — the legacy redirect matched a SUBSTRING of the whole request URI.
	//
	// `$legacy_page` is an arbitrary provider-supplied string and `$request_uri` includes the
	// query, so `strpos()` produced a redirect LOOP (a provider whose id appears inside its
	// own legacy string matches the redirect TARGET too), sent a merchant to the wrong
	// provider's tab (`shipping` is a prefix of `shipping-pro`), and hijacked unrelated admin
	// URLs that merely contained the slug.
	//
	// Both halves are pure functions, so they are tested directly rather than through
	// `maybe_redirect_legacy()`, which ends in `exit`.
	// -----------------------------------------------------------------------

	/**
	 * Calls a private STATIC method.
	 *
	 * @param string $method method name.
	 * @param array  $args   arguments.
	 * @return mixed
	 */
	private function call_private_static( string $method, array $args = [] ) {
		$ref = new \ReflectionMethod( Settings_Page_Registry::class, $method );

		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}

		return $ref->invokeArgs( null, $args );
	}

	/**
	 * The shape providers actually register: the leading segment is the PAGE VALUE with no
	 * `page=` in front of it. `parse_str()` alone reads it as an empty-valued argument named
	 * `wc-settings`, which would match nothing.
	 */
	public function test_parse_admin_query_reads_the_leading_segment_as_the_page(): void {
		$this->assertSame(
			[
				'page'    => 'wc-settings',
				'tab'     => 'shipping',
				'section' => 'quarry',
			],
			$this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=quarry' ] )
		);
	}

	public function test_parse_admin_query_also_reads_an_ordinary_query_string(): void {
		$this->assertSame(
			[
				'page' => 'wc-status',
				'tab'  => 'logs',
			],
			$this->call_private_static( 'parse_admin_query', [ '?page=wc-status&tab=logs' ] )
		);
	}

	public function test_parse_admin_query_returns_nothing_for_an_empty_string(): void {
		$this->assertSame( [], $this->call_private_static( 'parse_admin_query', [ '' ] ) );
	}

	/**
	 * Reproduction 1 from the card: the redirect TARGET used to match the needle, so every
	 * request bounced again and the tab became unreachable behind "too many redirects".
	 */
	public function test_the_redirect_target_does_not_match_the_legacy_declaration(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=cdek' ] );
		$target   = $this->call_private_static( 'parse_admin_query', [ 'page=woodev-settings&tab=cdek' ] );

		$this->assertFalse( $this->call_private_static( 'query_matches', [ $target, $expected ] ) );
	}

	/**
	 * Reproduction 2a: `shipping` is a prefix of `shipping-pro`, so the narrower provider used
	 * to swallow the broader one's legacy page.
	 */
	public function test_a_prefix_section_does_not_match_a_longer_one(): void {
		$narrow  = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=cdek' ] );
		$request = $this->call_private_static( 'parse_admin_query', [ 'page=wc-settings&tab=shipping&section=cdek-pro' ] );

		$this->assertFalse( $this->call_private_static( 'query_matches', [ $request, $narrow ] ) );
	}

	/**
	 * Reproduction 2b, and the one a merchant reaches by clicking a log file: an unrelated
	 * admin URL that merely CONTAINS the slug.
	 */
	public function test_an_unrelated_admin_url_containing_the_slug_does_not_match(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=cdek' ] );
		$request  = $this->call_private_static(
			'parse_admin_query',
			[ 'page=wc-status&tab=logs&log_file=cdek-2026-08-20.log' ]
		);

		$this->assertFalse( $this->call_private_static( 'query_matches', [ $request, $expected ] ) );
	}

	/**
	 * The control every negative above needs: the legacy page itself STILL redirects. Without
	 * it, all four would pass for a matcher that had stopped matching anything.
	 */
	public function test_control_the_real_legacy_page_still_matches(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=cdek' ] );
		$request  = $this->call_private_static( 'parse_admin_query', [ 'page=wc-settings&tab=shipping&section=cdek' ] );

		$this->assertTrue( $this->call_private_static( 'query_matches', [ $request, $expected ] ) );
	}

	/**
	 * SUBSET, not equality: a legacy URL carrying arguments the provider never declared is
	 * still that legacy page.
	 */
	public function test_extra_request_arguments_do_not_prevent_a_match(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=cdek' ] );
		$request  = $this->call_private_static(
			'parse_admin_query',
			[ 'page=wc-settings&tab=shipping&section=cdek&paged=2&_wpnonce=abc' ]
		);

		$this->assertTrue( $this->call_private_static( 'query_matches', [ $request, $expected ] ) );
	}

	/**
	 * Argument ORDER is not part of the identity — a merchant's bookmark may carry any order.
	 */
	public function test_argument_order_does_not_matter(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&section=cdek' ] );
		$request  = $this->call_private_static( 'parse_admin_query', [ 'section=cdek&page=wc-settings&tab=shipping' ] );

		$this->assertTrue( $this->call_private_static( 'query_matches', [ $request, $expected ] ) );
	}

	/**
	 * The MAJOR a critic pass found in the merged fix: `parse_str()` LOSES information, and
	 * every loss here widens the match into a false positive.
	 *
	 * An array-style declaration built an ARRAY, the first version dropped every non-scalar,
	 * and the argument vanished from the declaration entirely — so a request that does not
	 * carry it AT ALL matched and redirected. Measured before the fix:
	 * `wc-settings&tab=shipping&a[]=1` parsed to just `page` + `tab`.
	 */
	public function test_an_array_style_declaration_keeps_its_argument(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&tab=shipping&a[]=1' ] );

		$this->assertArrayHasKey( 'a[]', $expected, 'the argument must survive parsing, not be dropped' );

		$request = $this->call_private_static( 'parse_admin_query', [ 'page=wc-settings&tab=shipping' ] );

		$this->assertFalse(
			$this->call_private_static( 'query_matches', [ $request, $expected ] ),
			'a request missing a declared argument must not match'
		);
	}

	/**
	 * The other half of the same MAJOR: `parse_str()` NORMALISES keys, turning `.` and a space
	 * into `_`. Declaration `a.b=1` and request `a%20b=1` both became `a_b=1` and matched,
	 * despite being different arguments.
	 */
	public function test_keys_that_parse_str_would_have_collapsed_stay_distinct(): void {
		$dotted  = $this->call_private_static( 'parse_admin_query', [ 'p=x&a.b=1' ] );
		$spaced  = $this->call_private_static( 'parse_admin_query', [ 'p=x&a%20b=1' ] );

		$this->assertArrayHasKey( 'a.b', $dotted );
		$this->assertArrayHasKey( 'a b', $spaced );
		$this->assertFalse( $this->call_private_static( 'query_matches', [ $spaced, $dotted ] ) );
	}

	/**
	 * The control for both: a scalar declaration with an ENCODED value still matches its own
	 * request. Without it, the two tests above would pass for a parser that had stopped
	 * decoding anything and simply never matched.
	 */
	public function test_control_an_encoded_scalar_value_still_matches(): void {
		$expected = $this->call_private_static( 'parse_admin_query', [ 'wc-settings&section=a%20b' ] );
		$request  = $this->call_private_static( 'parse_admin_query', [ 'page=wc-settings&section=a%20b&x=1' ] );

		$this->assertSame( 'a b', $expected['section'] );
		$this->assertTrue( $this->call_private_static( 'query_matches', [ $request, $expected ] ) );
	}

	/**
	 * An EMPTY declaration is a subset of everything, so `query_matches()` says true — which
	 * is why `maybe_redirect_legacy()` refuses it before asking. Pinned here so the caller's
	 * guard is not deleted as redundant by someone reading only this function.
	 */
	public function test_an_empty_declaration_matches_everything_which_is_why_the_caller_guards_it(): void {
		$request = $this->call_private_static( 'parse_admin_query', [ 'page=anything' ] );

		$this->assertTrue( $this->call_private_static( 'query_matches', [ $request, [] ] ) );
	}

	public function test_build_sections_serializes_an_ordinary_sections_actions_without_callback(): void {
		$tool     = Shipping_Tool::create( 'sync', 'Статусы', 'Описание', 'Обновить статусы сейчас', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[ Settings_Section::create( 'export', 'Выгрузка заказов', [ 'token' ] )->with_actions( [ $tool ] ) ]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertArrayNotHasKey( 'is_tools', $sections[0], 'still an ordinary section' );
		$this->assertSame( 'sync', $sections[0]['actions'][0]['id'] );
		$this->assertSame( 'Обновить статусы сейчас', $sections[0]['actions'][0]['button'] );
		$this->assertArrayNotHasKey( 'callback', $sections[0]['actions'][0] );
	}

	public function test_build_sections_omits_the_actions_key_when_there_are_none(): void {
		$provider = Settings_Provider::create( 'cdek', 'СДЭК', $this->make_connection_handler(), [ Settings_Section::create( 'general', 'Общие', [ 'token' ] ) ] );

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertArrayNotHasKey( 'actions', $sections[0] );
	}

	public function test_build_sections_flags_a_stacked_section_and_leaves_the_others_as_they_were(): void {
		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[
				Settings_Section::create( 'one', 'One', [ 'token' ] )->stacked( 'Client-Id: 1' ),
				Settings_Section::create( 'two', 'Two', [ 'token' ] )->stacked(),
				Settings_Section::create( 'plain', 'Plain', [ 'token' ] ),
			]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertTrue( $sections[0]['stacked'] );
		$this->assertSame( 'Client-Id: 1', $sections[0]['subtitle'] );
		$this->assertTrue( $sections[1]['stacked'] );
		$this->assertArrayNotHasKey( 'subtitle', $sections[1] );
		$this->assertArrayNotHasKey( 'stacked', $sections[2] );
		$this->assertArrayNotHasKey( 'account_tab', $sections[0] );
	}

	public function test_build_sections_flags_an_account_tab_as_stacked_and_leaves_the_others_without_the_flag(): void {
		$provider = Settings_Provider::create(
			'ozon',
			'Ozon',
			$this->make_connection_handler(),
			[
				Settings_Section::create( 'shop', 'Shop', [ 'token' ] )->account_tab(),
				Settings_Section::create( 'shared', 'Shared', [ 'token' ] )->stacked(),
			]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertTrue( $sections[0]['account_tab'] );
		$this->assertTrue( $sections[0]['stacked'] );
		$this->assertArrayNotHasKey( 'subtitle', $sections[0] );
		$this->assertArrayNotHasKey( 'account_tab', $sections[1] );
	}

	public function test_build_sections_flags_advanced_actions_and_carries_a_copy_field_only_for_a_section_that_asked(): void {
		$sync     = Shipping_Tool::create( 'sync', 'Статусы', '', 'Обновить', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$extra    = Shipping_Tool::create( 'extra', 'Типы', 'Объяснение', 'Дополнительное', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$provider = Settings_Provider::create(
			'mp',
			'Marketplace',
			$this->make_connection_handler(),
			[
				Settings_Section::create( 'tuned', 'Tuned', [ 'token' ] )
					->with_actions( [ $sync, $extra ], Settings_Section::ACTIONS_ROW )
					->with_advanced_actions( [ 'extra' ], 'Дополнительно' )
					->with_copy_field( 'Адрес', 'https://shop.example/hook' ),
				Settings_Section::create( 'plain', 'Plain', [ 'token' ] )->with_actions( [ $sync, $extra ], Settings_Section::ACTIONS_ROW ),
			]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertArrayNotHasKey( 'advanced', $sections[0]['actions'][0] );
		$this->assertTrue( $sections[0]['actions'][1]['advanced'] );
		$this->assertSame( 'Дополнительно', $sections[0]['advanced_actions_label'] );
		$this->assertSame( [ 'label' => 'Адрес', 'value' => 'https://shop.example/hook' ], $sections[0]['copy_field'] );
		$this->assertArrayNotHasKey( 'advanced', $sections[1]['actions'][1], 'a section that never asked keeps its schema as it was' );
		$this->assertArrayNotHasKey( 'advanced_actions_label', $sections[1] );
		$this->assertArrayNotHasKey( 'copy_field', $sections[1] );
	}

	public function test_build_sections_serialises_actions_layout_only_when_a_section_asks_for_the_row(): void {
		$tool     = Shipping_Tool::create( 'sync', 'Статусы', '', 'Обновить', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[
				Settings_Section::create( 'row', 'Row', [ 'token' ] )->with_actions( [ $tool ], Settings_Section::ACTIONS_ROW ),
				Settings_Section::create( 'default', 'Default', [ 'token' ] )->with_actions( [ $tool ] ),
				Settings_Section::create( 'unknown', 'Unknown', [ 'token' ] )->with_actions( [ $tool ], 'columns' ),
			]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertSame( 'row', $sections[0]['actions_layout'] );
		$this->assertArrayNotHasKey( 'actions_layout', $sections[1], 'the default layout is not serialised: the delivery schema stays as it was' );
		$this->assertArrayNotHasKey( 'actions_layout', $sections[2], 'a layout the client does not know is dropped' );
	}

	public function test_build_sections_serialises_a_group_footnote_through_wp_kses_post_and_only_when_set(): void {
		Functions\when( 'wp_kses_post' )->alias(
			static function ( string $html ): string {
				return str_replace( '<script>', '', $html );
			}
		);

		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[
				Settings_Section::create( 'prices', 'Цены', [ 'token' ] )->with_groups(
					[ Settings_Group::create( 'p', 'Цены и наценка' )->with_fields( [ 'token' ] )->with_footnote( '<p>Пример: 1000</p><script>' ) ]
				),
				Settings_Section::create( 'plain', 'Plain', [ 'token' ] )->with_groups( [ Settings_Group::create( 'g', 'G' )->with_fields( [ 'token' ] ) ] ),
			]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertSame( '<p>Пример: 1000</p>', $sections[0]['groups'][0]['footnote'] );
		$this->assertArrayNotHasKey( 'footnote', $sections[1]['groups'][0] );
	}

	public function test_build_sections_resolves_section_and_group_help_against_the_plugin_table(): void {
		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[
				Settings_Section::create( 'prices', 'Цены', [ 'token' ] )
					->with_help( [ 'topic' => 'prices', 'text' => 'how_to_set_up' ] )
					->with_groups( [ Settings_Group::create( 'p', 'Наценка' )->with_fields( [ 'token' ] )->with_help( 'prices-problems' ) ] ),
				Settings_Section::create( 'plain', 'Plain', [ 'token' ] )->with_help( 'unknown-topic' )->with_groups( [ Settings_Group::create( 'g', 'G' )->with_fields( [ 'token' ] ) ] ),
			]
		);
		$topics   = [
			'prices'          => 'https://woodev.ru/docs/prices/',
			'prices-problems' => 'https://woodev.ru/docs/prices/#chastye-problemy',
		];

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider, $topics ] );

		$this->assertSame(
			[
				'url'   => 'https://woodev.ru/docs/prices/',
				'text'  => 'Подробнее как настроить',
				'label' => 'Подробнее как настроить (откроется в новой вкладке)',
			],
			$sections[0]['help']
		);
		$this->assertSame( 'https://woodev.ru/docs/prices/#chastye-problemy', $sections[0]['groups'][0]['help']['url'] );
		$this->assertArrayNotHasKey( 'help', $sections[1], 'a topic the table does not know draws no link' );
		$this->assertArrayNotHasKey( 'help', $sections[1]['groups'][0], 'a group that declared none serialises as before' );
	}

	public function test_build_sections_draws_no_help_without_a_plugin_table(): void {
		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[ Settings_Section::create( 'prices', 'Цены', [ 'token' ] )->with_help( 'prices' ) ]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertArrayNotHasKey( 'help', $sections[0] );
	}

	public function test_build_sections_omits_the_groups_key_when_none_are_declared(): void {
		$tool     = Shipping_Tool::create( 'sync', 'Статусы', '', 'Обновить', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$provider = Settings_Provider::create( 'cdek', 'СДЭК', $this->make_connection_handler(), [ Settings_Section::create( 'general', 'Общие', [ 'token' ] )->with_actions( [ $tool ] ) ] );

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertArrayNotHasKey( 'groups', $sections[0], 'an ungrouped section serialises exactly as before' );
		$this->assertSame( [ 'id', 'label', 'description', 'fields', 'actions' ], array_keys( $sections[0] ) );
	}

	public function test_build_sections_serialises_groups_with_their_members_in_section_order(): void {
		$sync  = Shipping_Tool::create( 'sync', 'Статусы', '', 'Обновить', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$on    = Shipping_Tool::create( 'hooks_on', 'Вебхуки', '', 'Подключить', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$off   = Shipping_Tool::create( 'hooks_off', 'Вебхуки', '', 'Отключить', static fn( array $args ): Tool_Result => Tool_Result::success() );
		$group = Settings_Group::create( 'hooks', 'Вебхуки', 'Описание' )->with_actions( [ 'hooks_off', 'hooks_on' ] )->with_notice( 'Только локально' );

		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[ Settings_Section::create( 'export', 'Выгрузка', [ 'token' ] )->with_actions( [ $sync, $on, $off ] )->with_groups( [ $group ] ) ]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertSame(
			[
				[
					'id'          => 'hooks',
					'title'       => 'Вебхуки',
					'description' => 'Описание',
					'notice'      => 'Только локально',
					'fields'      => [],
					'actions'     => [ 'hooks_on', 'hooks_off' ],
				],
			],
			$sections[0]['groups'],
			'members come out in the SECTION\'s order; the ungrouped action stays out'
		);
		$this->assertCount( 3, $sections[0]['actions'], 'the flat action list is unchanged' );
	}

	public function test_build_sections_gives_a_field_to_the_first_group_that_names_it_and_drops_unknown_ids_and_empty_groups(): void {
		$first  = Settings_Group::create( 'a', 'A' )->with_fields( [ 'token', 'ghost' ] );
		$second = Settings_Group::create( 'b', 'B' )->with_fields( [ 'token' ] )->with_actions( [ 'missing' ] );

		$provider = Settings_Provider::create(
			'cdek',
			'СДЭК',
			$this->make_connection_handler(),
			[ Settings_Section::create( 'export', 'Выгрузка', [ 'token' ] )->with_groups( [ $first, $second ] ) ]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertCount( 1, $sections[0]['groups'], 'the second group has nothing left, so it is omitted' );
		$this->assertSame( 'a', $sections[0]['groups'][0]['id'] );
		$this->assertSame( [ 'token' ], $sections[0]['groups'][0]['fields'], 'the unknown "ghost" id is ignored' );
	}

	private function table_provider( $handler ): Settings_Provider {
		$table = Settings_Table::create( 'Сервис', [ 'key' => 'Ключ API', 'check' => '' ] )->with_column_tip( 'key', 'Где взять ключ' )->with_row(
			'api',
			'API',
			[
				'key'   => Settings_Table::field( 'token' ),
				'check' => Settings_Table::check( 'api', [ 'token' ], 'Проверить' ),
			]
		)->with_row( 'lost', 'Lost', [ 'key' => Settings_Table::field( 'ghost' ) ] )
			->with_row_link( 'api', 'https://example.com/keys', 'Получить ключ API (откроется в новой вкладке)' );

		return Settings_Provider::create(
			'carrier',
			'Перевозчик',
			$handler,
			[ Settings_Section::create( 'services', 'Сервисы', [ 'token' ] )->with_groups( [ Settings_Group::create( 'table', 'Сервисы' )->with_table( $table ) ] ) ]
		);
	}

	public function test_build_sections_serialises_a_group_table_and_drops_a_cell_of_an_unknown_field(): void {
		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $this->table_provider( $this->make_connection_handler() ) ] );
		$group    = $sections[0]['groups'][0];

		$this->assertSame( [ 'token' ], $group['fields'], 'the table field is the group\'s member; the unknown "ghost" is not' );
		$this->assertSame( 'Сервис', $group['table']['row_title'] );
		$this->assertSame( [
				[ 'id' => 'key', 'label' => 'Ключ API', 'tooltip' => 'Где взять ключ' ],
				[ 'id' => 'check', 'label' => '', 'tooltip' => '' ],
			], $group['table']['columns'] );
		$this->assertSame( [ 'api', 'lost' ], array_column( $group['table']['rows'], 'id' ) );
		$this->assertSame( [ 'key', 'check' ], array_keys( (array) $group['table']['rows'][0]['cells'] ) );
		$this->assertSame( [], (array) $group['table']['rows'][1]['cells'], 'a row whose only field is unknown keeps no cell' );
		$this->assertSame( [ 'url' => 'https://example.com/keys', 'label' => 'Получить ключ API (откроется в новой вкладке)' ], $group['table']['rows'][0]['link'] );
		$this->assertArrayNotHasKey( 'link', $group['table']['rows'][1], 'a row without a link serialises none' );
	}

	public function test_a_table_check_knows_whether_the_handler_can_test_it_and_what_the_last_check_said(): void {
		$plain  = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $this->table_provider( $this->make_connection_handler() ) ] );
		$status = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $this->table_provider( $this->make_connection_handler_with_status() ) ] );

		$plain_check  = ( (array) $plain[0]['groups'][0]['table']['rows'][0]['cells'] )['check'];
		$status_check = ( (array) $status[0]['groups'][0]['table']['rows'][0]['cells'] )['check'];

		$this->assertTrue( $plain_check['supports_test'] );
		$this->assertArrayNotHasKey( 'status', $plain_check );
		$this->assertSame( 'Подключено', $status_check['status']['message'] );
		$this->assertSame( 'api', $status_check['connection'] );
	}

	public function test_build_sections_puts_a_field_action_on_its_field_only(): void {
		$tool     = Shipping_Tool::create( 'refresh', 'Список', 'Загрузит заново.', 'Обновить список', static fn() => null );
		$provider = Settings_Provider::create(
			'post',
			'Почта',
			$this->make_connection_handler(),
			[ Settings_Section::create( 'general', 'Общие', [ 'token' ] )->with_field_actions( [ 'token' => $tool, 'ghost' => $tool ] ) ]
		);

		$sections = $this->call_private( Settings_Page_Registry::instance(), 'build_sections', [ $provider ] );

		$this->assertSame( $tool->to_array(), $sections[0]['fields']['token']['action'] );
		$this->assertSame( [ 'token' ], array_keys( $sections[0]['fields'] ), 'an undeclared field is not invented' );
		$this->assertArrayNotHasKey( 'actions', $sections[0], 'a field action is not drawn under the fields too' );
	}
}
