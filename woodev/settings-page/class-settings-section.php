<?php
/**
 * Settings-page section descriptor.
 *
 * @package Woodev\Framework\Settings
 */

namespace Woodev\Framework\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Groups setting ids under one labelled section within a settings tab.
 *
 * The settings-page analogue of the setup wizard's Step grouping primitive.
 *
 * @since 2.0.2
 */
final class Settings_Section {
	/**
	 * Layout flag of {@see self::with_actions()}: the buttons sit in one row, the first primary, the rest secondary,
	 * with the result line under the row — instead of one card per button.
	 */
	public const ACTIONS_ROW = 'row';

	/**
	 * @var string section id.
	 */
	private string $id;

	/**
	 * @var string section label (sub-heading).
	 */
	private string $label;

	/**
	 * @var string[] referenced Woodev_Setting ids.
	 */
	private array $setting_ids;

	/**
	 * @var string optional section description (shown under the sub-tab).
	 */
	private string $description;

	/**
	 * @var bool whether this section is a self-contained connection block.
	 */
	private bool $is_connection = false;

	/**
	 * @var string label for the block's primary action button (e.g. «Проверить»/«Подключить»).
	 */
	private string $action_label = '';

	/**
	 * Whether this section is a registry-backed tools block (#505). Deliberately
	 * a separate flag from {@see self::$is_connection} rather than overloading
	 * it — the React branch a tools block renders is different from a
	 * connection block's.
	 *
	 * @var bool
	 */
	private bool $is_tools = false;

	/**
	 * Tool descriptors for a tools block. Empty unless {@see self::$is_tools}.
	 *
	 * @var array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool>
	 */
	private array $tools = [];

	/**
	 * Buttons rendered UNDER an ordinary section's fields — see {@see self::with_actions()}. Always empty
	 * for a connection or tools block.
	 *
	 * @var array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool>
	 */
	private array $actions = [];

	/**
	 * Buttons beside single fields, keyed by setting id — see {@see self::with_field_actions()}.
	 *
	 * @var array<string, \Woodev\Framework\Shipping\Settings\Shipping_Tool>
	 */
	private array $field_actions = [];

	/**
	 * How the client lays the actions out: empty for the default (one card per button), {@see self::ACTIONS_ROW} for a row.
	 *
	 * @var string
	 */
	private string $actions_layout = '';

	/**
	 * Ids of the actions the client tucks into a collapsed block — see {@see self::with_advanced_actions()}.
	 *
	 * @var string[]
	 */
	private array $advanced_action_ids = [];

	/**
	 * Heading of the collapsed block of advanced actions.
	 *
	 * @var string
	 */
	private string $advanced_actions_label = '';

	/**
	 * A fact the merchant copies — `[ label, value ]`, empty when none. See {@see self::with_copy_field()}.
	 *
	 * @var array{label:string,value:string}|array{}
	 */
	private array $copy_field = [];

	/**
	 * Titled cards that gather some of this section's fields and actions — see {@see self::with_groups()}.
	 * Always empty for a connection or tools block.
	 *
	 * @var array<int, Settings_Group>
	 */
	private array $groups = [];

	/**
	 * What a client draws for a connection block shown as an account card — see {@see self::with_card()}.
	 *
	 * @var array<string, mixed>
	 */
	private array $card = [];

	/**
	 * Whether the client draws this section stacked under its own heading — see {@see self::stacked()}.
	 *
	 * @var bool
	 */
	private bool $stacked = false;

	/**
	 * Muted line next to the heading of a stacked section.
	 *
	 * @var string
	 */
	private string $subtitle = '';

	/**
	 * Whether this section is one account's block, which the client shows as a tab of its own — see {@see self::account_tab()}.
	 *
	 * @var bool
	 */
	private bool $account_tab = false;

	/**
	 * The declared «Подробнее…» link — `[ topic, text ]`, empty when none ({@see \Woodev\Framework\Help\Help_Links}).
	 *
	 * @var array{topic:string,text:string}|array{}
	 */
	private array $help = [];

	/**
	 * Use one of the named constructors instead — {@see self::create()},
	 * {@see self::create_connection()} or {@see self::create_tools()}. Private so that a call
	 * site has to NAME the kind it is building rather than spell it out in positional
	 * booleans; that is all privacy buys here.
	 *
	 * It does NOT make those three the only way this object comes into existence, and an
	 * earlier draft of this docblock claimed it did.
	 * `ReflectionClass::newInstanceWithoutConstructor()` skips it entirely, and there is no
	 * `__unserialize()` to validate a hydrated one. Validation therefore lives in TWO places
	 * on purpose: {@see self::create_tools()} refuses a bad descriptor loudly, where the
	 * author who can fix it is standing, and {@see self::get_tools()} filters on read, which
	 * is what makes the CLASS of the returned elements a guarantee for every reader.
	 *
	 * The positional shape here stays deliberately dumb: it assigns, and decides nothing.
	 * Naming the kind is the named constructors' job.
	 *
	 * @since 2.0.2
	 */
	private function __construct( string $id, string $label, array $setting_ids, string $description = '', bool $is_connection = false, string $action_label = '', bool $is_tools = false, array $tools = [] ) {
		$this->id            = $id;
		$this->label         = $label;
		$this->setting_ids   = array_values( $setting_ids );
		$this->description   = $description;
		$this->is_connection = $is_connection;
		$this->action_label  = $action_label;
		$this->is_tools       = $is_tools;
		$this->tools          = array_values( $tools );
	}

	/**
	 * Builds an ORDINARY section — a labelled group of setting fields.
	 *
	 * One of three named constructors, one per section KIND (#514 m6). The kind used to be
	 * spelled out at the call site as a run of positional booleans and spacer arguments
	 * (`create( 'tools', …, [], …, false, '', true, $tools )`), which let a caller set
	 * `is_connection` and `is_tools` at once.
	 *
	 * MEASURED, because the obvious guess is wrong: such a section does NOT fail to render.
	 * `src/settings-page/section-view.js` tests `is_connection` first and returns, so a
	 * dual-kind section renders as a connection block and its tools are silently dropped —
	 * a section that quietly loses half of what it declared, which is worse than one that
	 * visibly fails. The kinds are mutually exclusive, so each gets its own entry point and
	 * no call site can name two.
	 *
	 * @since 2.0.2
	 *
	 * @param string   $id          section id.
	 * @param string   $label       section label.
	 * @param string[] $setting_ids referenced setting ids. An EMPTY list means the section
	 *                              declares zero fields — never "all of them"; see
	 *                              {@see Settings_Page_Registry::build_sections()} for why
	 *                              that differs from the handler-level convention.
	 * @param string   $description optional description shown under the sub-tab.
	 * @return self
	 */
	public static function create( string $id, string $label, array $setting_ids, string $description = '' ): self {
		return new self( $id, $label, $setting_ids, $description );
	}

	/**
	 * Builds a CONNECTION section — a self-contained block whose primary output is an action
	 * button, with zero or more credential fields above it.
	 *
	 * `$action_label` is required and sits ahead of `$description` on purpose: a connection
	 * block with no button label renders a nameless button, so it is not an optional detail
	 * the way a description is.
	 *
	 * @since 2.0.2
	 *
	 * @param string   $id           section id.
	 * @param string   $label        section label.
	 * @param string[] $setting_ids  referenced setting ids; may be empty (a handshake block
	 *                               such as a carrier's LK widget has no input fields at all).
	 * @param string   $action_label label for the block's primary action button.
	 * @param string   $description  optional description shown under the sub-tab.
	 * @return self
	 */
	public static function create_connection( string $id, string $label, array $setting_ids, string $action_label, string $description = '' ): self {
		return new self( $id, $label, $setting_ids, $description, true, $action_label );
	}

	/**
	 * Builds a TOOLS section — a registry-backed block of actions over the tab's data (#505).
	 *
	 * Takes no setting ids: a tools block is fields-less by construction, which is what the
	 * whole kind means.
	 *
	 * This is the LOUD half of tool validation (#514 m6, critic N3): a non-conforming entry
	 * is dropped here with a notice naming the call site, exactly as the `FILTER_TOOLS`
	 * filter door drops one
	 * ({@see \Woodev\Framework\Shipping\Settings\Shipping_Tools_Registry::collect()}) — never
	 * thrown, because a fatal on this path takes down the settings page for every tab, not
	 * just this section.
	 *
	 * It is NOT the only door, and it is not what makes the type safe for readers: privacy
	 * does not survive reflection or unserialisation. {@see self::get_tools()} carries that
	 * guarantee. What this method adds is the diagnosis — the read-side filter cannot name a
	 * call site, because an object that bypassed this method has none to name.
	 *
	 * @since 2.0.2
	 *
	 * @param string                                                        $id          section id.
	 * @param string                                                        $label       section label.
	 * @param array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool> $tools       tool descriptors; anything else is dropped with a notice.
	 * @param string                                                        $description optional description shown under the sub-tab.
	 * @return self
	 */
	public static function create_tools( string $id, string $label, array $tools, string $description = '' ): self {
		$conforming = [];

		foreach ( $tools as $tool ) {
			if ( ! $tool instanceof \Woodev\Framework\Shipping\Settings\Shipping_Tool ) {
				_doing_it_wrong(
					__METHOD__,
					'A Settings_Section tools entry does not implement Shipping_Tool; it was ignored.',
					'2.0.2'
				);
				continue;
			}

			$conforming[] = $tool;
		}

		return new self( $id, $label, [], $description, false, '', true, $conforming );
	}

	/**
	 * A copy of this ORDINARY section with action buttons under its fields — «Обновить статусы сейчас»
	 * beside the export settings, say. Each action is a {@see \Woodev\Framework\Shipping\Settings\Shipping_Tool},
	 * run through the same REST route and result shape as an «Инструменты» tool, but scoped to this tab: its
	 * id need not be unique across carriers.
	 *
	 * A connection or tools block takes none (its own React branch would drop them silently): the call is
	 * reported and the section returned unchanged. An entry that is not a `Shipping_Tool` is dropped with a
	 * notice, like {@see self::create_tools()}.
	 *
	 * @since 2.0.2
	 *
	 * @param array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool> $actions the action tools.
	 * @param string                                                        $layout  optional, {@see self::ACTIONS_ROW} draws one row of buttons; anything else keeps the default layout.
	 * @return self
	 */
	public function with_actions( array $actions, string $layout = '' ): self {
		if ( $this->is_connection || $this->is_tools ) {
			_doing_it_wrong( __METHOD__, 'Only an ordinary Settings_Section can carry actions; the call was ignored.', '2.0.2' );

			return $this;
		}

		$copy                 = clone $this;
		$copy->actions        = [];
		$copy->actions_layout = self::ACTIONS_ROW === $layout ? self::ACTIONS_ROW : '';

		foreach ( $actions as $action ) {
			if ( ! $action instanceof \Woodev\Framework\Shipping\Settings\Shipping_Tool ) {
				_doing_it_wrong( __METHOD__, 'A Settings_Section action does not implement Shipping_Tool; it was ignored.', '2.0.2' );
				continue;
			}

			$copy->actions[] = $action;
		}

		return $copy;
	}

	/**
	 * A copy whose row of action buttons keeps some of them out of sight: the named actions (already added with
	 * {@see self::with_actions()}) go into a collapsed block under `$label`, each with its one-line explanation, so the
	 * everyday buttons stay few. Meant for the {@see self::ACTIONS_ROW} layout.
	 *
	 * @since 2.1.13
	 *
	 * @param string[] $action_ids Ids of the actions to tuck away.
	 * @param string   $label      Heading of the collapsed block, «Дополнительно».
	 * @return self
	 */
	public function with_advanced_actions( array $action_ids, string $label ): self {
		$copy                         = clone $this;
		$copy->advanced_action_ids    = array_values( array_map( 'strval', $action_ids ) );
		$copy->advanced_actions_label = $label;

		return $copy;
	}

	/**
	 * Ids of the actions the client collapses under {@see self::get_advanced_actions_label()}.
	 *
	 * @since 2.1.13
	 *
	 * @return string[]
	 */
	public function get_advanced_action_ids(): array {
		return $this->advanced_action_ids;
	}

	/**
	 * Heading of the collapsed block of advanced actions, empty when there is none.
	 *
	 * @since 2.1.13
	 *
	 * @return string
	 */
	public function get_advanced_actions_label(): string {
		return $this->advanced_actions_label;
	}

	/**
	 * A copy that shows one value in a read-only field with a «Копировать» button, above the section's description: the address
	 * the merchant pastes into another service. A plain text cannot carry a button (the description is filtered markup).
	 *
	 * @since 2.1.13
	 *
	 * @param string $label Name of the value, shown in the label column.
	 * @param string $value The value, plain text.
	 * @return self
	 */
	public function with_copy_field( string $label, string $value ): self {
		$copy             = clone $this;
		$copy->copy_field = [
			'label' => $label,
			'value' => $value,
		];

		return $copy;
	}

	/**
	 * The copyable value, empty when the section has none.
	 *
	 * @since 2.1.13
	 *
	 * @return array{label:string,value:string}|array{}
	 */
	public function get_copy_field(): array {
		return $this->copy_field;
	}

	/**
	 * The action buttons of an ordinary section, filtered to `Shipping_Tool` on read like {@see self::get_tools()}.
	 *
	 * @since 2.0.2
	 *
	 * @return array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool>
	 */
	public function get_actions(): array {
		return array_values(
			array_filter(
				$this->actions,
				static function ( $action ): bool {
					return $action instanceof \Woodev\Framework\Shipping\Settings\Shipping_Tool;
				}
			)
		);
	}

	/**
	 * A copy of this ORDINARY section with a button beside single fields — «Обновить список» beside a select of the carrier's
	 * pickup points, say. The map is `setting id => Shipping_Tool`: one button per field, run through the same REST route as
	 * {@see self::with_actions()}, so tool ids must be unique within the tab. The callback sees the STORED settings, not what
	 * is typed on the page. Return {@see \Woodev\Framework\Shipping\Settings\Tool_Result::with_options()} to replace the
	 * field's options on the page without a reload; the merchant's unsaved edits stay.
	 *
	 * The button is drawn for a field that has a label above or beside its control; a toggle, a fields table and a connection
	 * block draw none, and an id the section does not declare is ignored. The tool's name is not shown; its description is the
	 * button's accessible description. A tool with a selector has nowhere to draw it and is dropped with a notice, as is
	 * an entry that is not a `Shipping_Tool`. A connection or tools block takes none.
	 *
	 * @since 2.1.38
	 *
	 * @param array<string, \Woodev\Framework\Shipping\Settings\Shipping_Tool> $actions setting id => button.
	 * @return self
	 */
	public function with_field_actions( array $actions ): self {
		if ( $this->is_connection || $this->is_tools ) {
			_doing_it_wrong( __METHOD__, 'Only an ordinary Settings_Section can carry field actions; the call was ignored.', '2.1.38' );

			return $this;
		}

		$copy                = clone $this;
		$copy->field_actions = [];

		foreach ( $actions as $setting_id => $action ) {
			if ( ! $action instanceof \Woodev\Framework\Shipping\Settings\Shipping_Tool ) {
				_doing_it_wrong( __METHOD__, 'A Settings_Section field action does not implement Shipping_Tool; it was ignored.', '2.1.38' );
				continue;
			}

			if ( [] !== $action->get_selector_names() ) {
				_doing_it_wrong( __METHOD__, 'A field action cannot have a selector; it was ignored.', '2.1.38' );
				continue;
			}

			$copy->field_actions[ (string) $setting_id ] = $action;
		}

		return $copy;
	}

	/**
	 * The buttons beside single fields, filtered to `Shipping_Tool` on read like {@see self::get_tools()}.
	 *
	 * @since 2.1.38
	 *
	 * @return array<string, \Woodev\Framework\Shipping\Settings\Shipping_Tool> keyed by setting id.
	 */
	public function get_field_actions(): array {
		return array_filter(
			$this->field_actions,
			static function ( $action ): bool {
				return $action instanceof \Woodev\Framework\Shipping\Settings\Shipping_Tool;
			}
		);
	}

	/**
	 * Every button of this section the REST route can run: a tools block's tools, or an ordinary section's actions under the
	 * fields and beside them. Their ids share one namespace across the tab.
	 *
	 * @since 2.1.38
	 *
	 * @return array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool>
	 */
	public function get_runnable_tools(): array {
		if ( $this->is_tools ) {
			return $this->get_tools();
		}

		return array_merge( $this->get_actions(), array_values( $this->get_field_actions() ) );
	}

	/**
	 * How the client lays the actions out: `''` (the default) or {@see self::ACTIONS_ROW}.
	 *
	 * @since 2.1.6
	 *
	 * @return string
	 */
	public function get_actions_layout(): string {
		return $this->actions_layout;
	}

	/**
	 * A copy of this ORDINARY section whose related fields and actions are gathered into titled cards.
	 *
	 * Each {@see Settings_Group} names the section's fields ({@see Settings_Group::with_fields()}) and actions
	 * ({@see Settings_Group::with_actions()}) by id; ids the section does not declare are ignored when the
	 * schema is built, so this may be called before or after {@see self::with_actions()}. Whatever no group
	 * names renders exactly as it did without groups. A group renders where its first field is declared (a
	 * group with no field after every field), so declaration order of the section's own setting ids sets the
	 * order of the cards.
	 *
	 * A connection or tools block takes none (its own React branch would drop them silently): the call is
	 * reported and the section returned unchanged. An entry that is not a `Settings_Group`, or reuses an
	 * earlier group's id, is dropped with a notice.
	 *
	 * @since 2.0.2
	 *
	 * @param array<int, Settings_Group> $groups the groups, in declaration order.
	 * @return self
	 */
	public function with_groups( array $groups ): self {
		if ( $this->is_connection || $this->is_tools ) {
			_doing_it_wrong( __METHOD__, 'Only an ordinary Settings_Section can carry groups; the call was ignored.', '2.0.2' );

			return $this;
		}

		$copy         = clone $this;
		$copy->groups = [];
		$seen         = [];

		foreach ( $groups as $group ) {
			if ( ! $group instanceof Settings_Group ) {
				_doing_it_wrong( __METHOD__, 'A Settings_Section group is not a Settings_Group; it was ignored.', '2.0.2' );
				continue;
			}

			if ( isset( $seen[ $group->get_id() ] ) ) {
				_doing_it_wrong( __METHOD__, sprintf( 'Settings_Section group id "%s" is declared twice; the second was ignored.', $group->get_id() ), '2.0.2' );
				continue;
			}

			$seen[ $group->get_id() ] = true;
			$copy->groups[]           = $group;
		}

		return $copy;
	}

	/**
	 * A copy of this CONNECTION section that the client draws as a card instead of a sub-tab: title, identifier, a switch and
	 * the buttons, with the block's own fields (and its «Проверить подключение») opening under the card.
	 *
	 * The array is data for the client (plain scalars and arrays), handed to it as the section's `card`. An ordinary or tools
	 * block takes none: the call is reported and the section returned unchanged.
	 *
	 * @since 2.1.5
	 *
	 * @param array<string, mixed> $card the card's data.
	 * @return self
	 */
	public function with_card( array $card ): self {
		if ( ! $this->is_connection ) {
			_doing_it_wrong( __METHOD__, 'Only a connection Settings_Section can be drawn as a card; the call was ignored.', '2.1.5' );

			return $this;
		}

		$copy       = clone $this;
		$copy->card = $card;

		return $copy;
	}

	/**
	 * A copy of this section that the client draws stacked: its title as a heading (with a muted line beside it) and the block under
	 * it, one section after another on the tab, with no sub-tabs. For a tab whose sections are one per account, so each account
	 * reads as its own block instead of a sub-tab.
	 *
	 * @since 2.1.5
	 *
	 * @param string $subtitle Muted text next to the heading, plain text (the account's identifier, say).
	 * @return self
	 */
	public function stacked( string $subtitle = '' ): self {
		$copy           = clone $this;
		$copy->stacked  = true;
		$copy->subtitle = $subtitle;

		return $copy;
	}

	/**
	 * A copy that is one account's block of a tab that lists the accounts one after another. The client draws the accounts of such a
	 * tab as tabs named after each section's title and shows one account at a time; with a single account it draws the block
	 * with no tabs. A section like this is stacked too, so it never becomes a sub-tab of the page.
	 *
	 * @since 2.1.15
	 *
	 * @return self
	 */
	public function account_tab(): self {
		$copy              = clone $this;
		$copy->stacked     = true;
		$copy->account_tab = true;

		return $copy;
	}

	/**
	 * Whether the client shows this section as an account's tab ({@see self::account_tab()}).
	 *
	 * @since 2.1.15
	 *
	 * @return bool
	 */
	public function is_account_tab(): bool {
		return $this->account_tab;
	}

	/**
	 * A copy that carries a «Подробнее…» link under the section's description. The address is not named here: the
	 * topic is looked up in the owning plugin's help table when the page is built, and a topic it does not know
	 * draws nothing.
	 *
	 * @since 2.1.11
	 *
	 * @param string|array<string,string> $help A topic, or `[ 'topic' => …, 'text' => Help_Links::TEXT_* ]`.
	 * @return self
	 */
	public function with_help( $help ): self {
		$copy       = clone $this;
		$copy->help = \Woodev\Framework\Help\Help_Links::declaration( $help ) ?? [];

		return $copy;
	}

	/**
	 * The declared help link, empty when none.
	 *
	 * @since 2.1.11
	 *
	 * @return array{topic:string,text:string}|array{}
	 */
	public function get_help(): array {
		return $this->help;
	}

	/**
	 * Whether the client draws this section stacked ({@see self::stacked()}).
	 *
	 * @since 2.1.5
	 *
	 * @return bool
	 */
	public function is_stacked(): bool {
		return $this->stacked;
	}

	/**
	 * The muted line beside a stacked section's heading, empty when there is none.
	 *
	 * @since 2.1.5
	 *
	 * @return string
	 */
	public function get_subtitle(): string {
		return $this->subtitle;
	}

	/**
	 * The card data of a connection section, empty when it is a plain block.
	 *
	 * @since 2.1.5
	 *
	 * @return array<string, mixed>
	 */
	public function get_card(): array {
		return $this->card;
	}

	/**
	 * The groups of an ordinary section, filtered to `Settings_Group` on read like {@see self::get_actions()}.
	 *
	 * @since 2.0.2
	 *
	 * @return array<int, Settings_Group>
	 */
	public function get_groups(): array {
		return array_values(
			array_filter(
				$this->groups,
				static function ( $group ): bool {
					return $group instanceof Settings_Group;
				}
			)
		);
	}

	/**
	 * The connection id of every check cell of this section's group tables, in declaration order.
	 *
	 * The tab's handler must be told which handler tests them, like a connection block's id.
	 *
	 * @since 2.0.26
	 *
	 * @return string[]
	 */
	public function get_table_check_ids(): array {
		$ids = [];

		foreach ( $this->get_groups() as $group ) {
			$table = $group->get_table();
			$ids   = null === $table ? $ids : array_merge( $ids, $table->get_check_ids() );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The fields a table's check cell reads, when one of this section's groups holds a check with that connection id.
	 *
	 * @since 2.0.26
	 *
	 * @param string $connection_id id of the check cell ({@see Settings_Table::check()}).
	 * @return string[]|null Null when no group's table has that check.
	 */
	public function find_table_check( string $connection_id ): ?array {
		foreach ( $this->get_groups() as $group ) {
			$table = $group->get_table();
			$found = null === $table ? null : $table->find_check( $connection_id );

			if ( null !== $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * Returns the section description.
	 *
	 * @since 2.0.2
	 *
	 * @return string
	 */
	public function get_description(): string {
		return $this->description;
	}

	/**
	 * Returns the section id.
	 *
	 * @since 2.0.2
	 *
	 * @return string
	 */
	public function get_id(): string {
		return $this->id;
	}

	/**
	 * Returns the section label.
	 *
	 * @since 2.0.2
	 *
	 * @return string
	 */
	public function get_label(): string {
		return $this->label;
	}

	/**
	 * Returns the referenced setting ids.
	 *
	 * @since 2.0.2
	 *
	 * @return string[]
	 */
	public function get_setting_ids(): array {
		return $this->setting_ids;
	}

	/**
	 * Whether this section is a self-contained connection block.
	 *
	 * @since 2.0.2
	 *
	 * @return bool
	 */
	public function is_connection(): bool {
		return $this->is_connection;
	}

	/**
	 * Returns the primary action button label for a connection block.
	 *
	 * @since 2.0.2
	 *
	 * @return string
	 */
	public function get_action_label(): string {
		return $this->action_label;
	}

	/**
	 * Whether this section is a registry-backed tools block.
	 *
	 * @since 2.0.2
	 *
	 * @return bool
	 */
	public function is_tools(): bool {
		return $this->is_tools;
	}

	/**
	 * Returns the tool descriptors. Empty unless {@see self::is_tools()}.
	 *
	 * FILTERS ON READ, and that is what makes the return type a guarantee rather than a
	 * hope. {@see self::create_tools()} already refuses a non-conforming entry loudly, but
	 * constructor privacy is not what keeps this array clean: `ReflectionClass::
	 * newInstanceWithoutConstructor()` builds this `final` class without running the
	 * constructor at all, and `ReflectionProperty` then writes `$tools` directly —
	 * reproduced, and the removed `build_sections()` loop body fatals on it with
	 * `Call to a member function to_array() on string`. Unserialisation is the same story:
	 * there is no `__unserialize()` here to validate anything.
	 *
	 * So the write-side check cannot be the only one. Doing it HERE serves every reader from
	 * one place — {@see Settings_Page_Registry::build_sections()} and
	 * `Woodev_REST_API_Settings_Page::run_tool()`, which never had a check of its own — which
	 * is what #514 m6 (critic N3) asked for: one place that validates both paths, rather than
	 * each reader re-asking and one of them forgetting to.
	 *
	 * WHAT A CLASS FILTER BUYS, AND WHAT IT DOES NOT. `instanceof` answers "is this the type I
	 * publish", which is what stops a duck-typed impostor. It does NOT answer "was this object
	 * ever constructed": an instance hand-built past its own constructor with
	 * `newInstanceWithoutConstructor()` is a real one, passes here, and then fatals on its
	 * first typed-property read with `must not be accessed before initialization`. That is
	 * true of EVERY class in PHP with typed properties, it is true identically on `main`
	 * (measured — `build_sections()` fatals at `$section->get_id()` before it ever reaches a
	 * tool, so no tools guard ever protected against it), and no `instanceof` anywhere can
	 * change it. The guarantee here is the CLASS, deliberately, and that is the whole of it.
	 *
	 * Silent by design. The actionable notice belongs at the registration call, where the
	 * author who can fix it is standing; a drop here means the object never went through
	 * that door, so there is no call site to name.
	 *
	 * @since 2.0.2
	 *
	 * @return array<int, \Woodev\Framework\Shipping\Settings\Shipping_Tool>
	 */
	public function get_tools(): array {
		return array_values(
			array_filter(
				$this->tools,
				static function ( $tool ): bool {
					return $tool instanceof \Woodev\Framework\Shipping\Settings\Shipping_Tool;
				}
			)
		);
	}
}
