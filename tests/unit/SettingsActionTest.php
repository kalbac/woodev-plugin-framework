<?php
/**
 * Unit tests for Settings_Action — the neutral action descriptor of a settings section (#1671).
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit;

use Woodev\Framework\Settings\Settings_Action;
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
}
