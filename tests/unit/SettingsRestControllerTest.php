<?php
namespace Woodev\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Settings\Coupled_Settings_Save;
use Woodev\Framework\Settings\Settings_Action;
use Woodev\Framework\Settings\Settings_Section;
use Woodev\Framework\Shipping\Settings\{Shipping_Tool, Shipping_Tools_Registry, Tool_Result};

require_once dirname( __DIR__, 2 ) . '/woodev/api/class-api-base.php';
require_once dirname( __DIR__, 2 ) . '/woodev/class-plugin-exception.php';
require_once dirname( __DIR__, 2 ) . '/woodev/rest-api/controllers/class-rest-api-settings-page.php';
require_once dirname( __DIR__, 2 ) . '/woodev/settings-page/interface-connection-test.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-shipping-tool.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-tool-result.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-shipping-tools-registry.php';

class SettingsRestControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Shipping_Tools_Registry::reset_for_tests();
	}

	protected function tearDown(): void {
		Shipping_Tools_Registry::reset_for_tests();
		parent::tearDown();
	}

	private function tools_section( array $tools ) {
		$section = Mockery::mock();
		$section->shouldReceive( 'is_tools' )->andReturn( true );
		$section->shouldReceive( 'get_runnable_tools' )->andReturn( $tools );

		return $section;
	}

	private function request( array $params ) {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->andReturnUsing(
			static function ( $key ) use ( $params ) {
				return $params[ $key ] ?? null;
			}
		);

		return $request;
	}

	private function section( array $setting_ids ) {
		$section = Mockery::mock();
		$section->shouldReceive( 'get_setting_ids' )->andReturn( $setting_ids );

		return $section;
	}

	/**
	 * A connection-block section: `id`, `is_connection() === true`, and its declared
	 * setting ids — the subset {@see \Woodev_REST_API_Settings_Page::test_connection()}
	 * actually looks for, distinct from {@see self::section()}'s plain settings section.
	 */
	private function connection_section( string $id, array $setting_ids ) {
		$section = Mockery::mock();
		$section->shouldReceive( 'get_id' )->andReturn( $id );
		$section->shouldReceive( 'is_connection' )->andReturn( true );
		$section->shouldReceive( 'get_setting_ids' )->andReturn( $setting_ids );

		return $section;
	}

	/**
	 * Sets up a single expected `error_log()` call and writes its argument into
	 * the caller's `$captured` variable, passed by reference.
	 *
	 * @param mixed $captured Written by reference as soon as error_log() is called.
	 * @return void
	 */
	private function expect_one_error_log_call( &$captured ): void {
		$captured = null;
		Functions\expect( 'error_log' )
			->once()
			->with(
				Mockery::on(
					static function ( $message ) use ( &$captured ) {
						$captured = $message;
						return true;
					}
				)
			);
	}

	public function test_coupled_save_exceptions_return_a_safe_error_before_individual_writes(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$handler = Mockery::mock( Coupled_Settings_Save::class );
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )->once()->andReturn( [] );
		$handler->shouldReceive( 'save_coupled_values' )->once()->andThrow( new \RuntimeException( 'Rejected raw-SUBMITTED-SECRET' ) );
		$handler->shouldNotReceive( 'update_value' );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );
		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'marketplace' )->andReturn( $provider );

		$this->expect_one_error_log_call( $captured );
		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result = $controller->save( $this->request( [ 'provider_id' => 'marketplace', 'values' => [ 'api_key' => 'raw-SUBMITTED-SECRET' ] ] ) );

		$this->assertSame( 'woodev_settings_server_error', $result->get_error_code() );
		$this->assertSame( [ 'status' => 500 ], $result->get_error_data() );
		$this->assertStringNotContainsString( 'raw-SUBMITTED-SECRET', $result->get_error_message() );
		$this->assertStringNotContainsString( 'raw-SUBMITTED-SECRET', $captured );
	}

	/**
	 * #1595: the connection check's last segment was the generic `test`, which some sites' rewrite rules hijack
	 * (HTML instead of JSON). It is `verify` now; the old path must not come back.
	 */
	public function test_the_connection_check_route_ends_in_verify_not_test(): void {
		$routes = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( $namespace, $route ) use ( &$routes ) {
				$routes[] = $route;
				return true;
			}
		);

		( new \Woodev_REST_API_Settings_Page( Mockery::mock() ) )->register_routes();

		$this->assertContains( '/settings/(?P<provider_id>[\w-]+)/connection/(?P<connection_id>[\w-]+)/verify', $routes );

		foreach ( $routes as $route ) {
			$this->assertDoesNotMatchRegularExpression( '#/test$#', $route, 'No REST route may end in the generic word «test».' );
		}
	}

	public function test_get_schema_returns_registry_tabs(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_tabs' )->andReturn(
			[ [ 'id' => 'cdek', 'label' => 'СДЭК', 'capability' => 'manage_woocommerce', 'sections' => [] ] ]
		);

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->get_schema( $this->request( [] ) );

		$this->assertSame( 'cdek', $response['tabs'][0]['id'] );
	}

	public function test_save_unknown_provider_is_404(): void {
		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'ghost' )->andReturn( null );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->save( $this->request( [ 'provider_id' => 'ghost', 'values' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_unknown_provider', $result->get_error_code() );
	}

	public function test_save_persists_each_known_value(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )->once()->andReturn( [] );
		$handler->shouldReceive( 'update_value' )->once()->with( 'api_key', 'secret' );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->save( $this->request( [ 'provider_id' => 'cdek', 'values' => [ 'api_key' => 'secret' ] ] ) );

		$this->assertTrue( $response['saved'] );
		$this->assertSame( 'cdek', $response['provider'] );
	}

	public function test_save_drops_undeclared_keys(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )->once()->andReturn( [] );
		// Undeclared key must never reach the handler — not even to be 404-rejected.
		$handler->shouldNotReceive( 'update_value' );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->save( $this->request( [ 'provider_id' => 'cdek', 'values' => [ 'ghost' => 'x' ] ] ) );

		$this->assertTrue( $response['saved'] );
	}

	public function test_save_returns_error_map_when_validation_fails(): void {
		$handler = Mockery::mock();
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )
			->once()
			->andReturn( [ 'mode' => 'invalid mode' ] );
		$handler->shouldNotReceive( 'update_value' );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key', 'mode' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->save( $this->request( [ 'provider_id' => 'cdek', 'values' => [ 'api_key' => 'good', 'mode' => 'bad' ] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_invalid', $result->get_error_code() );
		$data = $result->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertSame( [ 'mode' => 'invalid mode' ], $data['errors'] );
	}

	public function test_save_persists_all_when_valid(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )->once()->andReturn( [] );
		$handler->shouldReceive( 'update_value' )->once()->with( 'api_key', 'good' );
		$handler->shouldReceive( 'update_value' )->once()->with( 'mode', 'live' );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key', 'mode' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->save( $this->request( [ 'provider_id' => 'cdek', 'values' => [ 'api_key' => 'good', 'mode' => 'live' ] ] ) );

		$this->assertTrue( $response['saved'] );
		$this->assertSame( 'cdek', $response['provider'] );
	}

	// -----------------------------------------------------------------------
	// #594 — every log sink that renders a caught exception's getMessage() now
	// routes it through \Woodev_API_Base::redact_secret_log_text() first, since
	// the \Throwable can come from a Settings Handler / carrier client the
	// plugin registers, which never passed through Woodev_API_Base's own
	// redaction. REDACTION test: a secret in the message reaches error_log()
	// masked. CONTROL test: a message with no secret reaches error_log()
	// byte-for-byte. Both assert the COMPLETE RENDERED LINE, never a
	// substring, per the standing operator rule.
	// -----------------------------------------------------------------------

	/**
	 * save()'s catch of \Throwable around the handler's update_value() call —
	 * foreign because the handler is a Settings Handler the plugin registers.
	 */
	public function test_save_redacts_a_secret_in_a_foreign_persist_exception_message(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )->once()->andReturn( [] );
		$handler->shouldReceive( 'update_value' )->once()->with( 'api_key', 'secret' )->andThrow(
			new \Exception( 'carrier rejected api_key=LIVESECRET' )
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$captured = null;
		$this->expect_one_error_log_call( $captured );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->save( $this->request( [ 'provider_id' => 'cdek', 'values' => [ 'api_key' => 'secret' ] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_server_error', $result->get_error_code() );
		$this->assertSame(
			'[woodev] settings save failed on "api_key": carrier rejected api_key=' . 'L****T',
			$captured
		);
	}

	/**
	 * Control for the save() persist site: no secret in the message, rendered
	 * line untouched byte-for-byte.
	 */
	public function test_save_leaves_a_persist_exception_message_without_a_secret_untouched(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$handler = Mockery::mock();
		$handler->shouldReceive( 'filter_visible_values' )->andReturnUsing( static fn( $values ) => $values );
		$handler->shouldReceive( 'validate_values' )->once()->andReturn( [] );
		$handler->shouldReceive( 'update_value' )->once()->with( 'api_key', 'secret' )->andThrow(
			new \Exception( 'options table write failed' )
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->section( [ 'api_key' ] ) ] );
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$captured = null;
		$this->expect_one_error_log_call( $captured );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$controller->save( $this->request( [ 'provider_id' => 'cdek', 'values' => [ 'api_key' => 'secret' ] ] ) );

		$this->assertSame(
			'[woodev] settings save failed on "api_key": options table write failed',
			$captured
		);
	}

	// ----- test_connection() -----
	//
	// HIGHEST RISK SITE IN THE WHOLE CARD: this is literally the code that
	// checks a carrier's credentials, so a credential in the exception text is
	// the expected case, not an exotic one.

	/**
	 * test_connection()'s catch of \Throwable around the handler's test_connection()
	 * call — foreign because the handler is a Settings Handler / carrier client the
	 * plugin registers.
	 */
	public function test_connection_redacts_a_secret_in_a_foreign_exception_message(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$handler = Mockery::mock( '\Woodev_Settings_Connection_Test' );
		$handler->shouldReceive( 'get_setting' )->with( 'api_key' )->andReturn( null );
		$handler->shouldReceive( 'get_value' )->with( 'api_key' )->andReturn( 'K' );
		$handler->shouldReceive( 'test_connection' )->once()->with( 'main', [ 'api_key' => 'K' ] )->andThrow(
			new \Exception( 'carrier rejected api_key=LIVESECRET' )
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->connection_section( 'main', [ 'api_key' ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$captured = null;
		$this->expect_one_error_log_call( $captured );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->test_connection(
			$this->request( [ 'provider_id' => 'cdek', 'connection_id' => 'main', 'values' => [] ] )
		);

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_connection_error', $result->get_error_code() );
		$this->assertSame(
			'[woodev] connection test failed for cdek/main: carrier rejected api_key=' . 'L****T',
			$captured
		);
	}

	/**
	 * #1028: a composite tab satisfies `instanceof Woodev_Settings_Connection_Test` for every block, so the
	 * controller asks it about THIS block — a block whose owning child cannot test answers 400, not a 500.
	 */
	public function test_connection_on_a_composite_whose_owner_cannot_test_is_a_400(): void {
		$child = Mockery::mock( '\Woodev_Abstract_Settings' );
		$child->shouldReceive( 'get_settings' )->andReturn( [ 'api_key' => Mockery::mock( [ 'get_id' => 'api_key' ] ) ] );

		$composite = new \Woodev\Framework\Settings\Composite_Settings_Handler( 'cdek', [ $child ], [ 'main' => $child ] );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_handler' )->andReturn( $composite );
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->connection_section( 'main', [ 'api_key' ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->test_connection(
			$this->request( [ 'provider_id' => 'cdek', 'connection_id' => 'main', 'values' => [] ] )
		);

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_no_connection_test', $result->get_error_code() );
	}

	public function test_connection_on_a_composite_is_forwarded_to_the_owning_child(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$child = Mockery::mock( '\Woodev_Abstract_Settings, \Woodev_Settings_Connection_Test' );
		$child->shouldReceive( 'get_settings' )->andReturn( [ 'api_key' => Mockery::mock( [ 'get_id' => 'api_key' ] ) ] );
		$child->shouldReceive( 'get_setting' )->with( 'api_key' )->andReturn( null );
		$child->shouldReceive( 'get_value' )->with( 'api_key', true )->andReturn( 'K' );
		$child->shouldReceive( 'test_connection' )->once()->with( 'main', [ 'api_key' => 'K' ] )->andReturn( \Woodev_Connection_Result::success( 'ok' ) );

		$composite = new \Woodev\Framework\Settings\Composite_Settings_Handler( 'cdek', [ $child ], [ 'main' => $child ] );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_handler' )->andReturn( $composite );
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->connection_section( 'main', [ 'api_key' ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->test_connection(
			$this->request( [ 'provider_id' => 'cdek', 'connection_id' => 'main', 'values' => [] ] )
		);

		$this->assertTrue( $result['success'] );
	}

	/**
	 * Control for the connection-test site: no secret in the message, rendered
	 * line untouched byte-for-byte. Without this, a redactor that returned ''
	 * or mangled the line would pass silently.
	 */
	public function test_connection_leaves_a_message_without_a_secret_untouched(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$handler = Mockery::mock( '\Woodev_Settings_Connection_Test' );
		$handler->shouldReceive( 'get_setting' )->with( 'api_key' )->andReturn( null );
		$handler->shouldReceive( 'get_value' )->with( 'api_key' )->andReturn( 'K' );
		$handler->shouldReceive( 'test_connection' )->once()->with( 'main', [ 'api_key' => 'K' ] )->andThrow(
			new \Exception( 'carrier endpoint unreachable' )
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_handler' )->andReturn( $handler );
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->connection_section( 'main', [ 'api_key' ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$captured = null;
		$this->expect_one_error_log_call( $captured );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$controller->test_connection(
			$this->request( [ 'provider_id' => 'cdek', 'connection_id' => 'main', 'values' => [] ] )
		);

		$this->assertSame(
			'[woodev] connection test failed for cdek/main: carrier endpoint unreachable',
			$captured
		);
	}

	// ----- run_tool() (#505) -----

	public function test_run_tool_unknown_provider_is_404(): void {
		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'ghost' )->andReturn( null );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->run_tool( $this->request( [ 'provider_id' => 'ghost', 'tool_id' => 'sweep', 'args' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_unknown_provider', $result->get_error_code() );
	}

	public function test_run_tool_unknown_tool_is_404(): void {
		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'shipping' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->run_tool( $this->request( [ 'provider_id' => 'shipping', 'tool_id' => 'ghost', 'args' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_unknown_tool', $result->get_error_code() );
	}

	public function test_run_tool_refuses_an_action_id_declared_in_two_sections(): void {
		$ran    = false;
		$action = static function () use ( &$ran ): Shipping_Tool {
			return Shipping_Tool::create(
				'sync',
				'Синхронизировать',
				'',
				'Запустить',
				static function () use ( &$ran ): Tool_Result {
					$ran = true;

					return Tool_Result::success( 'Готово' );
				}
			);
		};

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn(
			[
				Settings_Section::create( 'export', 'Выгрузка', [] )->with_actions( [ $action() ] ),
				Settings_Section::create( 'advanced', 'Дополнительно', [] )->with_actions( [ $action() ] ),
			]
		);

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'shipping' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->run_tool( $this->request( [ 'provider_id' => 'shipping', 'tool_id' => 'sync', 'args' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_ambiguous_tool', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertFalse( $ran, 'neither section\'s action may run' );
	}

	public function test_run_tool_scopes_args_and_returns_the_result_payload(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$received = null;
		$tool     = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static function ( array $args ) use ( &$received ): Tool_Result {
				$received = $args;

				return Tool_Result::success( 'Готово' );
			},
			false,
			'',
			[ 'name' => 'provider_id', 'options' => [] ]
		);

		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $default = null ) use ( $tool ) {
				if ( Shipping_Tools_Registry::FILTER_TOOLS === $tag ) {
					return [ $tool ];
				}

				return $default;
			}
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [ $tool ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'shipping' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->run_tool(
			$this->request(
				[
					'provider_id' => 'shipping',
					'tool_id'     => 'sweep',
					'args'        => [ 'provider_id' => 'dadata', 'extra' => 'must-not-reach-the-callback' ],
				]
			)
		);

		$this->assertSame( [ 'provider_id' => 'dadata' ], $received );
		$this->assertTrue( $response['success'] );
		$this->assertSame( 'Готово', $response['message'] );
	}

	public function test_run_tool_callback_throwing_is_a_logged_500(): void {
		$tool = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static function ( array $args ): Tool_Result {
				throw new \RuntimeException( 'boom' );
			}
		);

		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $default = null ) use ( $tool ) {
				if ( Shipping_Tools_Registry::FILTER_TOOLS === $tag ) {
					return [ $tool ];
				}

				return $default;
			}
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [ $tool ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'shipping' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->run_tool( $this->request( [ 'provider_id' => 'shipping', 'tool_id' => 'sweep', 'args' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_tool_error', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
	}

	/**
	 * run_tool()'s catch of \Throwable around the Shipping_Tools_Registry::run() call —
	 * foreign because the tool callback is registered by the plugin.
	 */
	public function test_run_tool_redacts_a_secret_in_a_foreign_exception_message(): void {
		$tool = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static function ( array $args ): Tool_Result {
				throw new \RuntimeException( 'carrier rejected api_key=LIVESECRET' );
			}
		);

		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $default = null ) use ( $tool ) {
				if ( Shipping_Tools_Registry::FILTER_TOOLS === $tag ) {
					return [ $tool ];
				}

				return $default;
			}
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [ $tool ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'shipping' )->andReturn( $provider );

		$captured = null;
		$this->expect_one_error_log_call( $captured );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->run_tool( $this->request( [ 'provider_id' => 'shipping', 'tool_id' => 'sweep', 'args' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_tool_error', $result->get_error_code() );
		$this->assertSame(
			'[woodev] shipping tool run failed for shipping/sweep: carrier rejected api_key=' . 'L****T',
			$captured
		);
	}

	/**
	 * Control for the run_tool() site: no secret in the message, rendered line
	 * untouched byte-for-byte.
	 */
	public function test_run_tool_leaves_a_message_without_a_secret_untouched(): void {
		$tool = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static function ( array $args ): Tool_Result {
				throw new \RuntimeException( 'boom' );
			}
		);

		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $default = null ) use ( $tool ) {
				if ( Shipping_Tools_Registry::FILTER_TOOLS === $tag ) {
					return [ $tool ];
				}

				return $default;
			}
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [ $tool ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'shipping' )->andReturn( $provider );

		$captured = null;
		$this->expect_one_error_log_call( $captured );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$controller->run_tool( $this->request( [ 'provider_id' => 'shipping', 'tool_id' => 'sweep', 'args' => [] ] ) );

		$this->assertSame(
			'[woodev] shipping tool run failed for shipping/sweep: boom',
			$captured
		);
	}

	/**
	 * #514 T3. The `break 2` scoping in run_tool() only ever refused ids that existed
	 * NOWHERE — the previous 404 test passed for that trivial reason. This one gives the id
	 * a real home: `sweep` is registered in the tools registry AND declared by provider B,
	 * so a request naming provider A must still 404, and B's callback must not run.
	 *
	 * Both halves matter. Without the registration, `Shipping_Tools_Registry::run()` would
	 * refuse the id by itself and the test would pass with the controller's scoping deleted.
	 */
	public function test_run_tool_refuses_a_tool_declared_by_a_different_provider(): void {
		$ran  = false;
		$tool = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static function ( array $args ) use ( &$ran ): Tool_Result {
				$ran = true;

				return Tool_Result::success( 'Готово' );
			}
		);

		// The id IS live in the registry — this is what makes the refusal the controller's
		// own work rather than the registry's.
		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $default = null ) use ( $tool ) {
				if ( Shipping_Tools_Registry::FILTER_TOOLS === $tag ) {
					return [ $tool ];
				}

				return $default;
			}
		);

		// Provider A declares a tools section, just not THIS tool.
		$other = Shipping_Tool::create(
			'recount',
			'Пересчитать',
			'',
			'Пересчитать',
			static fn( array $args ): Tool_Result => Tool_Result::success()
		);

		$provider_a = Mockery::mock();
		$provider_a->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [ $other ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'tab-a' )->andReturn( $provider_a );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$result     = $controller->run_tool( $this->request( [ 'provider_id' => 'tab-a', 'tool_id' => 'sweep', 'args' => [] ] ) );

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woodev_settings_unknown_tool', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertFalse( $ran, "the other provider's callback must never run" );
	}

	/**
	 * The control for the test above: the SAME registered tool, requested at the provider
	 * that actually declares it, does run. Without this, the 404 assertion would pass for a
	 * run_tool() that refuses everything.
	 */
	public function test_control_the_same_tool_runs_at_the_provider_that_declares_it(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$ran  = false;
		$tool = Shipping_Tool::create(
			'sweep',
			'Проверить',
			'',
			'Проверить',
			static function ( array $args ) use ( &$ran ): Tool_Result {
				$ran = true;

				return Tool_Result::success( 'Готово' );
			}
		);

		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $default = null ) use ( $tool ) {
				if ( Shipping_Tools_Registry::FILTER_TOOLS === $tag ) {
					return [ $tool ];
				}

				return $default;
			}
		);

		$provider_b = Mockery::mock();
		$provider_b->shouldReceive( 'get_sections' )->andReturn( [ $this->tools_section( [ $tool ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'tab-b' )->andReturn( $provider_b );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->run_tool( $this->request( [ 'provider_id' => 'tab-b', 'tool_id' => 'sweep', 'args' => [] ] ) );

		$this->assertTrue( $ran );
		$this->assertTrue( $response['success'] );
	}

	public function test_run_tool_runs_a_neutral_action_of_a_tools_block_that_the_registry_never_saw(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$action = Settings_Action::create( 'rebuild', 'Каталог', '', 'Перестроить', static fn( array $args ): Tool_Result => Tool_Result::success( 'Готово' ) );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ Settings_Section::create_tools( 'tools', 'Инструменты', [ $action ] ) ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'market' )->andReturn( $provider );

		$controller = new \Woodev_REST_API_Settings_Page( $registry );
		$response   = $controller->run_tool( $this->request( [ 'provider_id' => 'market', 'tool_id' => 'rebuild', 'args' => [] ] ) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'Готово', $response['message'] );
	}

	public function test_run_tool_runs_an_ordinary_sections_action_button_that_is_not_in_the_registry(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, $default = null ) => $default );

		$ran  = false;
		$tool = Shipping_Tool::create(
			'sync_delivery_statuses',
			'Статусы',
			'',
			'Обновить статусы сейчас',
			static function ( array $args ) use ( &$ran ): Tool_Result {
				$ran = true;

				return Tool_Result::success( 'Статусы обновлены.' );
			}
		);

		$section = Mockery::mock();
		$section->shouldReceive( 'is_tools' )->andReturn( false );
		$section->shouldReceive( 'get_runnable_tools' )->andReturn( [ $tool ] );

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn( [ $section ] );

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'cdek' )->andReturn( $provider );

		$response = ( new \Woodev_REST_API_Settings_Page( $registry ) )->run_tool(
			$this->request( [ 'provider_id' => 'cdek', 'tool_id' => 'sync_delivery_statuses', 'args' => [] ] )
		);

		$this->assertTrue( $ran );
		$this->assertTrue( $response['success'] );
		$this->assertSame( 'Статусы обновлены.', $response['message'] );
	}

	public function test_run_tool_runs_a_field_action_and_answers_with_the_new_options(): void {
		Functions\when( 'rest_ensure_response' )->returnArg( 1 );

		$tool = Shipping_Tool::create(
			'refresh',
			'Список',
			'',
			'Обновить список',
			static fn( array $args ): Tool_Result => Tool_Result::success( 'Загружено.' )->with_options( [ '190000' => 'Пункт' ] )
		);

		$provider = Mockery::mock();
		$provider->shouldReceive( 'get_sections' )->andReturn(
			[ \Woodev\Framework\Settings\Settings_Section::create( 'export', 'Выгрузка', [ 'point' ] )->with_field_actions( [ 'point' => $tool ] ) ]
		);

		$registry = Mockery::mock();
		$registry->shouldReceive( 'get_provider' )->with( 'post' )->andReturn( $provider );

		$response = ( new \Woodev_REST_API_Settings_Page( $registry ) )->run_tool(
			$this->request( [ 'provider_id' => 'post', 'tool_id' => 'refresh', 'args' => [] ] )
		);

		$this->assertSame( [ [ 'value' => '190000', 'label' => 'Пункт' ] ], $response['options'] );
	}
}
