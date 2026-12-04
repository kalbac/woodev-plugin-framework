<?php
namespace Woodev\Tests\Unit;

use Brain\Monkey\Functions;
use Woodev\Framework\Settings\{Settings_Group, Settings_Section};
use Woodev\Framework\Shipping\Settings\{Shipping_Tool, Tool_Result};

require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-shipping-tool.php';
require_once dirname( __DIR__, 2 ) . '/woodev/shipping-method/settings/class-tool-result.php';


class SettingsSectionTest extends TestCase {

	public function test_create_exposes_id_label_and_setting_ids(): void {
		$section = Settings_Section::create( 'general', 'Общие', [ 'api_key', 'mode' ] );

		$this->assertSame( 'general', $section->get_id() );
		$this->assertSame( 'Общие', $section->get_label() );
		$this->assertSame( [ 'api_key', 'mode' ], $section->get_setting_ids() );
	}

	public function test_setting_ids_are_reindexed(): void {
		$section = Settings_Section::create( 'x', 'X', [ 2 => 'a', 5 => 'b' ] );

		$this->assertSame( [ 'a', 'b' ], $section->get_setting_ids() );
	}

	public function test_section_defaults_to_non_connection(): void {
		$section = Settings_Section::create( 'general', 'Общие', [ 'a' ] );

		$this->assertFalse( $section->is_connection() );
		$this->assertSame( '', $section->get_action_label() );
	}

	public function test_connection_section_carries_action_label(): void {
		$section = Settings_Section::create_connection( 'api', 'Подключение', [ 'token' ], 'Проверить', 'Креды API.' );

		$this->assertTrue( $section->is_connection() );
		$this->assertSame( 'Проверить', $section->get_action_label() );
	}

	public function test_section_defaults_to_non_tools(): void {
		$section = Settings_Section::create( 'general', 'Общие', [ 'a' ] );

		$this->assertFalse( $section->is_tools() );
		$this->assertSame( [], $section->get_tools() );
	}

	public function test_tools_section_carries_tool_descriptors(): void {
		$tool    = $this->make_tool( 'noop' );
		$section = Settings_Section::create_tools( 'tools', 'Инструменты', [ $tool ], 'Действия.' );

		$this->assertTrue( $section->is_tools() );
		$this->assertSame( [ $tool ], $section->get_tools() );
		$this->assertSame( 'Действия.', $section->get_description() );
	}

	/**
	 * A tools section is fields-less BY CONSTRUCTION (#514 m6) — create_tools() takes no
	 * setting ids at all, so there is no call site that can give one some.
	 */
	public function test_tools_section_declares_no_setting_ids(): void {
		$section = Settings_Section::create_tools( 'tools', 'Инструменты', [ $this->make_tool( 'noop' ) ] );

		$this->assertSame( [], $section->get_setting_ids() );
	}

	public function test_tools_are_reindexed(): void {
		$first  = $this->make_tool( 'a' );
		$second = $this->make_tool( 'b' );

		$section = Settings_Section::create_tools( 'tools', 'Инструменты', [ 5 => $first, 9 => $second ] );

		$this->assertSame( [ $first, $second ], $section->get_tools() );
	}

	/**
	 * #514 m6 / critic N3: create_tools() is the LOUD half of tool validation — it names the
	 * offending call site, which the read-side filter in get_tools() cannot. It is not the
	 * only door (see that method's own test below), and the guarantee both readers of
	 * get_tools() rely on is the accessor's, not this one's.
	 */
	public function test_create_tools_drops_a_non_conforming_entry_and_keeps_the_rest(): void {
		$conforming = $this->make_tool( 'sweep' );

		Functions\expect( '_doing_it_wrong' )->once();

		$section = Settings_Section::create_tools( 'tools', 'Инструменты', [ $conforming, 'not-a-tool' ] );

		$this->assertSame( [ $conforming ], $section->get_tools() );
	}

	/**
	 * The control for the test above: a conforming-only list raises nothing. Without it,
	 * `->once()` would pass for an implementation that warned on every entry.
	 */
	public function test_create_tools_is_silent_when_every_entry_conforms(): void {
		Functions\expect( '_doing_it_wrong' )->never();

		$section = Settings_Section::create_tools( 'tools', 'Инструменты', [ $this->make_tool( 'sweep' ) ] );

		$this->assertCount( 1, $section->get_tools() );
	}

	/**
	 * The critic's BLOCKER on #514 m6, promoted to a permanent test.
	 *
	 * Constructor privacy is NOT what keeps `$tools` clean.
	 * `ReflectionClass::newInstanceWithoutConstructor()` builds this `final` class without
	 * running the constructor, and `ReflectionProperty` then writes the array directly.
	 * With the validation living only in `create_tools()`, that object reached both readers
	 * of `get_tools()` and fatalled `Settings_Page_Registry::build_sections()` with
	 * `Call to a member function to_array() on string` — a whole-settings-page fatal, for
	 * every tab, from one plugin's descriptor.
	 *
	 * Reproduced before the fix; this pins the answer. `get_tools()` filters on READ, so the
	 * hydration route no longer matters to any reader.
	 */
	public function test_get_tools_filters_a_descriptor_hydrated_past_the_constructor(): void {
		$conforming = $this->make_tool( 'sweep' );
		$reflection = new \ReflectionClass( Settings_Section::class );
		$section    = $reflection->newInstanceWithoutConstructor();

		foreach ( [ 'id' => 'tools', 'label' => 'Инструменты', 'setting_ids' => [], 'description' => '', 'is_connection' => false, 'action_label' => '', 'is_tools' => true, 'tools' => [ $conforming, 'not-a-tool' ] ] as $property => $value ) {
			$handle = $reflection->getProperty( $property );

			// Required below PHP 8.1, a deprecated no-op from 8.5. CI runs 7.4 through 8.3, and
			// omitting it passed locally on 8.x while failing both lower jobs with
			// `ReflectionException: Cannot access non-public member`.
			if ( PHP_VERSION_ID < 80100 ) {
				$handle->setAccessible( true );
			}

			$handle->setValue( $section, $value );
		}

		$this->assertTrue( $section->is_tools() );
		$this->assertSame( [ $conforming ], $section->get_tools() );
	}

	/**
	 * The control: the same reflection route with a wholly conforming list returns it intact.
	 * Without it, the assertion above would also pass for a `get_tools()` that returned `[]`.
	 */
	public function test_control_get_tools_returns_a_conforming_hydrated_list_intact(): void {
		$first      = $this->make_tool( 'a' );
		$second     = $this->make_tool( 'b' );
		$reflection = new \ReflectionClass( Settings_Section::class );
		$section    = $reflection->newInstanceWithoutConstructor();

		foreach ( [ 'id' => 'tools', 'label' => 'Инструменты', 'setting_ids' => [], 'description' => '', 'is_connection' => false, 'action_label' => '', 'is_tools' => true, 'tools' => [ $first, $second ] ] as $property => $value ) {
			$handle = $reflection->getProperty( $property );

			// Required below PHP 8.1, a deprecated no-op from 8.5. CI runs 7.4 through 8.3, and
			// omitting it passed locally on 8.x while failing both lower jobs with
			// `ReflectionException: Cannot access non-public member`.
			if ( PHP_VERSION_ID < 80100 ) {
				$handle->setAccessible( true );
			}

			$handle->setValue( $section, $value );
		}

		$this->assertSame( [ $first, $second ], $section->get_tools() );
	}

	/**
	 * Builds a minimal conforming tool descriptor.
	 */
	private function make_tool( string $id ): Shipping_Tool {
		return Shipping_Tool::create(
			$id,
			'Проверить',
			'',
			'Проверить',
			static fn( array $args ): Tool_Result => Tool_Result::success()
		);
	}

	public function test_a_section_has_no_groups_by_default(): void {
		$this->assertSame( [], Settings_Section::create( 'export', 'Выгрузка', [ 'a' ] )->get_groups() );
	}

	public function test_with_groups_returns_a_copy_carrying_the_groups_and_leaves_the_original_alone(): void {
		$group   = Settings_Group::create( 'send', 'Отправка' )->with_fields( [ 'a' ] );
		$section = Settings_Section::create( 'export', 'Выгрузка', [ 'a' ] );
		$with    = $section->with_groups( [ $group ] );

		$this->assertSame( [], $section->get_groups(), 'immutable: the original has none' );
		$this->assertSame( [ $group ], $with->get_groups() );
		$this->assertSame( [ 'a' ], $with->get_setting_ids(), 'the fields stay' );
	}

	public function test_with_groups_drops_a_non_group_and_a_repeated_id_with_a_notice(): void {
		Functions\expect( '_doing_it_wrong' )->twice();

		$first = Settings_Group::create( 'send', 'Отправка' );
		$with  = Settings_Section::create( 'export', 'X', [] )->with_groups( [ 'nope', $first, Settings_Group::create( 'send', 'Дубль' ) ] );

		$this->assertSame( [ $first ], $with->get_groups() );
	}

	public function test_a_connection_or_tools_section_refuses_groups(): void {
		Functions\expect( '_doing_it_wrong' )->twice();

		$group      = Settings_Group::create( 'g', 'G' );
		$connection = Settings_Section::create_connection( 'api', 'API', [], 'Проверить' );
		$tools      = Settings_Section::create_tools( 'tools', 'Инструменты', [] );

		$this->assertSame( [], $connection->with_groups( [ $group ] )->get_groups() );
		$this->assertSame( [], $tools->with_groups( [ $group ] )->get_groups() );
	}

	public function test_a_group_is_immutable_and_deduplicates_its_members(): void {
		$empty = Settings_Group::create( 'send', 'Отправка', 'Описание' );
		$full  = $empty->with_fields( [ 'a', 'b', 'a' ] )->with_actions( [ 'x', 'x' ] )->with_notice( 'Только локально' );

		$this->assertSame( [], $empty->get_setting_ids() );
		$this->assertSame( [ 'a', 'b' ], $full->get_setting_ids() );
		$this->assertSame( [ 'x' ], $full->get_action_ids() );
		$this->assertSame( 'Только локально', $full->get_notice() );
		$this->assertSame( 'Описание', $full->get_description() );
		$this->assertSame( 'Отправка', $full->get_title() );
	}

	public function test_with_actions_returns_a_copy_carrying_the_buttons_and_leaves_the_original_alone(): void {
		$tool     = $this->make_tool( 'sync' );
		$section  = Settings_Section::create( 'export', 'Выгрузка заказов', [ 'a' ] );
		$with     = $section->with_actions( [ $tool ] );

		$this->assertSame( [], $section->get_actions(), 'immutable: the original has none' );
		$this->assertSame( [ $tool ], $with->get_actions() );
		$this->assertSame( [ 'a' ], $with->get_setting_ids(), 'the fields stay' );
		$this->assertFalse( $with->is_tools(), 'still an ordinary section' );
	}

	public function test_actions_layout_is_empty_unless_the_row_is_asked_for_and_a_copy_keeps_it(): void {
		$tool    = $this->make_tool( 'sync' );
		$section = Settings_Section::create( 'export', 'Выгрузка', [] );
		$row     = $section->with_actions( [ $tool ], Settings_Section::ACTIONS_ROW );

		$this->assertSame( '', $section->get_actions_layout() );
		$this->assertSame( '', $section->with_actions( [ $tool ] )->get_actions_layout() );
		$this->assertSame( '', $section->with_actions( [ $tool ], 'columns' )->get_actions_layout() );
		$this->assertSame( 'row', $row->get_actions_layout() );
		$this->assertSame( 'row', $row->stacked( 'x' )->get_actions_layout(), 'later copies keep the layout' );
	}

	public function test_a_group_footnote_is_set_on_a_copy(): void {
		$plain = Settings_Group::create( 'prices', 'Цены' );
		$noted = $plain->with_footnote( '<p>Пример</p>' );

		$this->assertSame( '', $plain->get_footnote() );
		$this->assertSame( '<p>Пример</p>', $noted->get_footnote() );
	}

	public function test_with_actions_drops_a_non_conforming_entry_with_a_notice(): void {
		Functions\expect( '_doing_it_wrong' )->once();

		$tool = $this->make_tool( 'sync' );
		$with = Settings_Section::create( 'export', 'X', [] )->with_actions( [ 'nope', $tool ] );

		$this->assertSame( [ $tool ], $with->get_actions() );
	}

	public function test_a_connection_or_tools_section_refuses_actions(): void {
		Functions\expect( '_doing_it_wrong' )->twice();

		$connection = Settings_Section::create_connection( 'api', 'API', [ 't' ], 'Проверить' );
		$tools      = Settings_Section::create_tools( 'tools', 'Инструменты', [] );

		$this->assertSame( [], $connection->with_actions( [ $this->make_tool( 'x' ) ] )->get_actions() );
		$this->assertSame( [], $tools->with_actions( [ $this->make_tool( 'x' ) ] )->get_actions() );
	}

	public function test_with_card_returns_a_copy_of_a_connection_section_carrying_the_card(): void {
		$section = Settings_Section::create_connection( 'api', 'API', [ 't' ], 'Проверить' );
		$with    = $section->with_card( [ 'title' => 'Shop' ] );

		$this->assertSame( [], $section->get_card(), 'immutable: the original has none' );
		$this->assertSame( [ 'title' => 'Shop' ], $with->get_card() );
		$this->assertTrue( $with->is_connection() );
	}

	public function test_an_ordinary_section_refuses_a_card(): void {
		Functions\expect( '_doing_it_wrong' )->once();

		$this->assertSame( [], Settings_Section::create( 'x', 'X', [] )->with_card( [ 'title' => 'Shop' ] )->get_card() );
	}

	public function test_stacked_returns_a_copy_drawn_under_its_own_heading(): void {
		$section = Settings_Section::create( 'a', 'A', [] );
		$stacked = $section->stacked( 'Client-Id: 1' );

		$this->assertFalse( $section->is_stacked(), 'immutable: the original is not stacked' );
		$this->assertTrue( $stacked->is_stacked() );
		$this->assertSame( 'Client-Id: 1', $stacked->get_subtitle() );
		$this->assertSame( '', $section->stacked()->get_subtitle() );
	}

	public function test_account_tab_returns_a_stacked_copy_the_client_draws_as_a_tab(): void {
		$section = Settings_Section::create( 'a', 'A', [] );
		$tab     = $section->account_tab();

		$this->assertFalse( $section->is_account_tab(), 'immutable: the original is not a tab' );
		$this->assertTrue( $tab->is_account_tab() );
		$this->assertTrue( $tab->is_stacked(), 'never a page sub-tab' );
		$this->assertSame( '', $tab->get_subtitle() );
	}

	public function test_with_field_actions_keys_buttons_by_setting_and_drops_what_cannot_be_drawn(): void {
		$refresh  = $this->make_tool( 'refresh' );
		$selector = Shipping_Tool::create( 'pick', 'P', '', 'P', static fn() => null, false, '', [ 'name' => 'provider', 'options' => [] ] );

		Functions\expect( '_doing_it_wrong' )->twice();

		$plain   = Settings_Section::create( 'a', 'A', [ 'point' ] );
		$section = $plain->with_field_actions( [ 'point' => $refresh, 'other' => $selector, 'third' => 'junk' ] );

		$this->assertSame( [ 'point' => $refresh ], $section->get_field_actions() );
		$this->assertSame( [], $plain->get_field_actions(), 'immutable: the original has none' );
	}

	public function test_with_field_actions_is_refused_by_a_tools_block(): void {
		$tools = Settings_Section::create_tools( 'tools', 'T', [ $this->make_tool( 'a' ) ] );

		Functions\expect( '_doing_it_wrong' )->once();

		$this->assertSame( $tools, $tools->with_field_actions( [ 'point' => $this->make_tool( 'b' ) ] ) );
	}

	public function test_runnable_tools_are_the_actions_and_the_field_actions(): void {
		$sync    = $this->make_tool( 'sync' );
		$refresh = $this->make_tool( 'refresh' );
		$section = Settings_Section::create( 'a', 'A', [ 'point' ] )->with_actions( [ $sync ] )->with_field_actions( [ 'point' => $refresh ] );

		$this->assertSame( [ $sync, $refresh ], $section->get_runnable_tools() );
		$this->assertSame( [ $sync ], Settings_Section::create_tools( 't', 'T', [ $sync ] )->get_runnable_tools() );
	}

	public function test_a_result_carries_options_only_when_asked_to(): void {
		$plain = Tool_Result::success( 'ok' );
		$pairs = $plain->with_options( [ [ 'value' => 190000, 'label' => 'Пункт' ] ] );

		$this->assertSame( [ 'success' => true, 'message' => 'ok' ], $plain->to_array() );
		$this->assertSame( [ [ 'value' => '190000', 'label' => 'Пункт' ] ], $pairs->to_array()['options'] );
		$this->assertSame(
			[ [ 'value' => '101000', 'label' => 'Старый' ], [ 'value' => '', 'label' => 'Не выбран' ] ],
			$plain->with_options( [ 101000 => 'Старый', '' => 'Не выбран' ] )->get_options()
		);
		$this->assertSame( [], $plain->with_options( [] )->to_array()['options'], 'an emptied list is an answer too' );
	}

	public function test_malformed_options_are_reported_and_left_out(): void {
		Functions\expect( '_doing_it_wrong' )->once();

		$result = Tool_Result::success()->with_options( [ [ 'value' => '1' ] ] );

		$this->assertNull( $result->get_options() );
		$this->assertArrayNotHasKey( 'options', $result->to_array() );
	}
}
