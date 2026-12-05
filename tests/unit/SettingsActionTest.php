<?php
/**
 * Unit tests for Settings_Action — the neutral action descriptor of a settings section (#1671).
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit;

use Woodev\Framework\Settings\Settings_Action;
use Woodev\Framework\Settings\Settings_Action_Result;
use Woodev\Framework\Settings\Settings_Section;
use Woodev\Framework\Shipping\Settings\{Shipping_Tool, Shipping_Tools_Registry, Tool_Result};

require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-shipping-tool.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-tool-result.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-shipping-tools-registry.php';

class SettingsActionTest extends TestCase {

	private function action(): Settings_Action {
		return Settings_Action::create( 'sync', 'Sync', 'Description', 'Run', static fn( array $args ): Tool_Result => Tool_Result::success( 'done' ) );
	}

	public function test_a_section_accepts_the_neutral_action_everywhere(): void {
		$action = $this->action();

		$tools  = Settings_Section::create_tools( 'tools', 'Tools', [ $action ] );
		$under  = Settings_Section::create( 'a', 'A', [ 'field' ] )->with_actions( [ $action ] );
		$beside = Settings_Section::create( 'b', 'B', [ 'field' ] )->with_field_actions( [ 'field' => $action ] );

		$this->assertSame( [ $action ], $tools->get_tools() );
		$this->assertSame( [ $action ], $under->get_actions() );
		$this->assertSame( [ 'field' => $action ], $beside->get_field_actions() );
	}

	public function test_the_neutral_action_is_not_a_shipping_tool(): void {
		$this->assertNotInstanceOf( Shipping_Tool::class, $this->action() );
	}

	public function test_a_shipping_tool_is_still_built_as_itself_and_is_an_action(): void {
		$tool = Shipping_Tool::create( 'sync', 'Sync', '', 'Run', static fn( array $args ): Tool_Result => Tool_Result::success() );

		$this->assertInstanceOf( Shipping_Tool::class, $tool );
		$this->assertInstanceOf( Settings_Action::class, $tool );
		$this->assertSame( [ $tool ], Settings_Section::create( 'a', 'A', [] )->with_actions( [ $tool ] )->get_actions() );
	}

	public function test_the_neutral_action_runs(): void {
		$result = Shipping_Tools_Registry::instance()->execute( $this->action(), [] );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'done', $result->get_message() );
	}

	public function test_an_action_runs_without_the_shipping_module(): void {
		$result = Settings_Action::create(
			'sync',
			'Sync',
			'',
			'Run',
			static fn( array $args ): Settings_Action_Result => Settings_Action_Result::success( implode( ',', array_keys( $args ) ) ),
			false,
			'',
			[ 'name' => 'city', 'options' => [] ]
		)->run( [ 'city' => 'a', 'forged' => 'b' ] );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'city', $result->get_message() );
		$this->assertNotInstanceOf( Tool_Result::class, $result );
	}

	public function test_a_disabled_action_never_reaches_its_callback(): void {
		$result = Settings_Action::create( 'sync', 'Sync', '', 'Run', fn() => $this->fail( 'The callback ran.' ), true, 'Not now' )->run( [] );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'Not now', $result->get_message() );
	}

	public function test_a_tool_result_is_still_returned_as_itself(): void {
		$own    = Tool_Result::success( 'done' );
		$action = Settings_Action::create( 'sync', 'Sync', '', 'Run', static fn(): Tool_Result => $own );

		$this->assertSame( $own, $action->run( [] ) );
		$this->assertSame( $own, Shipping_Tools_Registry::instance()->execute( $action, [] ) );
		$this->assertInstanceOf( Settings_Action_Result::class, $own );
	}

	public function test_the_shipping_runner_answers_a_neutral_result_under_the_shipping_name(): void {
		$action = Settings_Action::create(
			'sync',
			'Sync',
			'',
			'Run',
			static fn(): Settings_Action_Result => Settings_Action_Result::failure( 'no' )->with_options( [ 7 => 'Seven' ] )
		);

		$result = Shipping_Tools_Registry::instance()->execute( $action, [] );

		$this->assertInstanceOf( Tool_Result::class, $result );
		$this->assertSame(
			[
				'success' => false,
				'message' => 'no',
				'options' => [ [ 'value' => '7', 'label' => 'Seven' ] ],
			],
			$result->to_array()
		);
	}
}
