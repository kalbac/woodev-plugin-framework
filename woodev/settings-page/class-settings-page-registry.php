<?php
/**
 * Settings-page registry.
 *
 * @package Woodev\Framework\Settings
 */

namespace Woodev\Framework\Settings;

use Woodev\Framework\Help\Help_Links;
use Woodev\Framework\Marketplace\Marketplace_Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton aggregator for the neutral Woodev > Настройки page.
 *
 * Collects Settings_Provider descriptors from every active plugin's
 * get_settings_providers() seam plus framework-service stubs, resolves each
 * tab's capability, builds the aggregated schema, and registers the submenu,
 * React assets, and legacy-URL redirect.
 *
 * @since 2.0.2
 */
final class Settings_Page_Registry {

	/**
	 * @var string admin page slug.
	 */
	const PAGE_SLUG = 'woodev-settings';

	/**
	 * @var string the `page` value of every WooCommerce Admin screen — where a marketplace plugin's own «Настройки» lives.
	 */
	const WC_ADMIN_PAGE = 'wc-admin';

	/**
	 * @var self|null singleton.
	 */
	private static $instance = null;

	/**
	 * @var \Woodev_Plugin[] plugins that may contribute providers.
	 */
	private array $plugins = [];

	/**
	 * @var Settings_Provider[] framework-service providers (no owning plugin).
	 */
	private array $services = [];

	/**
	 * @var bool whether the shared hooks were added.
	 */
	private bool $hooked = false;

	/**
	 * @var array<string,array<int,array<string,mixed>>> memoized tabs for this request, keyed by placement ('' = the Woodev page).
	 */
	private $tabs_cache = [];

	/**
	 * @var array<int,array<string,mixed>>|null memoized provider entries for this request.
	 */
	private $entries_cache = null;

	/**
	 * Returns the singleton.
	 *
	 * @since 2.0.2
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * The URL of a tab of the settings page — the one builder every link to a tab goes through
	 * (plugin-list «Настройки» link, "not configured" notices, the legacy redirect).
	 *
	 * A provider of a {@see Marketplace_Plugin} lives on that plugin's own «Настройки» page, so its tab URL is that page
	 * with `tab=<id>` ('' when the plugin has no such page). Every other tab keeps the Woodev page URL, byte for byte.
	 *
	 * @since 2.0.27
	 *
	 * @param string $tab_id the tab id (= the provider id).
	 * @return string
	 */
	public static function get_tab_url( string $tab_id ): string {
		$marketplace_plugin = self::instance()->find_marketplace_plugin( $tab_id );

		if ( null !== $marketplace_plugin ) {
			return $marketplace_plugin->get_settings_tab_url( $tab_id );
		}

		return admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=' . rawurlencode( $tab_id ) );
	}

	/**
	 * The registered marketplace plugin that owns a tab, if any.
	 *
	 * Asks marketplace plugins only: a delivery plugin's providers are never built to answer a link, so the
	 * Woodev page's URLs cost nothing new and cannot start a provider-builds-a-link-builds-a-provider loop.
	 *
	 * @since 2.0.29
	 *
	 * @param string $tab_id the tab id (= the provider id).
	 * @return Marketplace_Plugin|null
	 */
	private function find_marketplace_plugin( string $tab_id ): ?Marketplace_Plugin {
		foreach ( $this->plugins as $plugin ) {
			if ( ! $plugin instanceof Marketplace_Plugin ) {
				continue;
			}

			foreach ( (array) $plugin->get_settings_providers() as $provider ) {
				if ( $provider instanceof Settings_Provider && $provider->get_id() === $tab_id ) {
					return $plugin;
				}
			}
		}

		return null;
	}

	/**
	 * Resolves a provider's capability per the spec rules.
	 *
	 * 1. explicit declaration wins; 2. WC-dependent plugin → manage_woocommerce;
	 * 3. otherwise neutral manage_options.
	 *
	 * @since 2.0.2
	 *
	 * @param string|null $declared       explicit capability or null.
	 * @param bool        $is_woocommerce whether the owning plugin is WC-dependent.
	 * @return string
	 */
	public static function resolve_capability( ?string $declared, bool $is_woocommerce ): string {
		if ( null !== $declared && '' !== $declared ) {
			return $declared;
		}

		return $is_woocommerce ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * Resolves the page (submenu) capability: the broadest-reach cap among tabs.
	 *
	 * A WordPress submenu carries a single capability, but a user should be able
	 * to open the page when they can access ANY tab. manage_woocommerce reaches a
	 * wider audience (admins + shop managers) than admin-only manage_options, so
	 * the page opens under the broadest cap present; per-tab visibility + the
	 * per-provider REST route still enforce the exact capability. Custom caps not
	 * in the reach table rank narrowest (a known SP-1 limitation — real plugins
	 * use the two standard caps).
	 *
	 * @since 2.0.2
	 *
	 * @param string[] $caps resolved per-tab capabilities.
	 * @return string
	 */
	public static function resolve_page_capability( array $caps ): string {
		$reach = [
			'manage_woocommerce' => 2,
			'manage_options'     => 1,
		];

		$best      = 'manage_options';
		$best_rank = 0;

		foreach ( $caps as $cap ) {
			$rank = $reach[ $cap ] ?? 0;
			if ( $rank > $best_rank ) {
				$best_rank = $rank;
				$best      = $cap;
			}
		}

		return $best;
	}

	/**
	 * Builds the cap-filtered, deduped tab list (pure; injectable for tests).
	 *
	 * Each entry: [ 'provider' => Settings_Provider, 'is_woocommerce' => bool ].
	 * Dedup is by provider id (first wins; a duplicate is reported with `_doing_it_wrong()`). Tabs whose resolved capability the
	 * current user lacks are omitted.
	 *
	 * @since 2.0.2
	 *
	 * @param array<int,array<string,mixed>> $entries provider entries.
	 * @param callable                       $can     predicate: (string $cap) => bool.
	 * @return array<int,array<string,mixed>> tab schema array.
	 */
	public function build_tabs( array $entries, callable $can ): array {
		$tabs = [];
		$seen = [];

		foreach ( $entries as $entry ) {
			$provider = $entry['provider'];
			$id       = $provider->get_id();

			if ( isset( $seen[ $id ] ) ) {
				// First wins, as ever — but a second provider under one tab id is a plugin bug
				// (a carrier's own tab under its plugin id beside the framework's, #1014), and
				// silently dropping a whole tab is the failure nobody can see.
				_doing_it_wrong(
					__METHOD__,
					sprintf(
						'Two settings providers share the tab id "%1$s" (%2$s kept, %3$s ignored). A tab id must be unique; a Shipping_Plugin adds its own sections through get_tab_settings_providers() instead of a second tab.',
						esc_html( $id ),
						esc_html( $this->describe_provider( $seen[ $id ] ) ),
						esc_html( $this->describe_provider( $provider ) )
					),
					'2.0.2'
				);
				continue;
			}
			$seen[ $id ] = $provider;

			$capability = self::resolve_capability(
				$provider->get_declared_capability(),
				! empty( $entry['is_woocommerce'] )
			);

			if ( ! $can( $capability ) ) {
				continue;
			}

			$tab = [
				'id'         => $id,
				'label'      => $provider->get_label(),
				'capability' => $capability,
				'sections'   => $this->build_sections( $provider, Help_Links::topics_of( $entry['plugin'] ?? null ) ),
			];

			// Only a tab that says what it is for carries the key, so the schema of every other tab is unchanged.
			if ( '' !== $provider->get_description() ) {
				$tab['description'] = $provider->get_description();
			}

			$tabs[] = $tab;
		}

		return $tabs;
	}

	/**
	 * Names a provider for a diagnostic: its label and the class of its handler, which is what
	 * tells the owning plugin's code apart from the framework's. The handler is untyped on the
	 * provider, so a non-object one is named by its type rather than fatalling the diagnostic.
	 *
	 * @since 2.0.2
	 *
	 * @param Settings_Provider $provider provider.
	 * @return string
	 */
	private function describe_provider( Settings_Provider $provider ): string {
		$handler = $provider->get_handler();

		return sprintf( '"%1$s" / %2$s', $provider->get_label(), is_object( $handler ) ? get_class( $handler ) : gettype( $handler ) );
	}

	/**
	 * Builds a provider's section schema (each section's fields resolved).
	 *
	 * @since 2.0.2
	 *
	 * @since 2.1.11 Takes the owning plugin's help table.
	 *
	 * @param Settings_Provider    $provider    provider.
	 * @param array<string,string> $help_topics the owning plugin's help table, topic => URL; empty for a framework service.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_sections( Settings_Provider $provider, array $help_topics = [] ): array {
		$handler  = $provider->get_handler();
		$sections = [];

		foreach ( $provider->get_sections() as $section ) {
			// A section's setting ids are a DECLARATION, not a filter: an empty
			// list means the section declares zero fields (a deliberate stub, or
			// a connection-only block). This differs from the handler-level
			// convention where get_settings( [] ) means "all settings" — that
			// convention is for callers with no declared subset at all (e.g. the
			// setup wizard's whole-tab schema), never for a section's own list.
			$setting_ids = $section->get_setting_ids();
			$entry       = [
				'id'          => $section->get_id(),
				'label'       => $section->get_label(),
				// Descriptions are rendered as markup by RawHTML so links work; constrain
				// that markup at the schema boundary just like other HTML descriptions.
				'description' => wp_kses_post( $section->get_description() ),
				'fields'      => empty( $setting_ids ) ? [] : Field_Schema::from_handler( $handler, $setting_ids, $provider->get_id(), $help_topics ),
			];

			$help = Help_Links::resolve( $section->get_help(), $help_topics );
			if ( null !== $help ) {
				$entry['help'] = $help;
			}

			if ( $section->is_tools() ) {
				$entry['is_tools'] = true;
				$entry['tools']    = [];

				// No instanceof gate here any more (#514 m6). Not because construction is
				// controlled -- it is not, reflection and unserialisation both bypass the
				// private constructor -- but because the ACCESSORS now filter to their own
				// declared types: Settings_Provider::get_sections() to Settings_Section, and
				// Settings_Section::get_tools() to Shipping_Tool. A wrong-class value cannot
				// reach this loop.
				//
				// An object of the RIGHT class that was never constructed still fatals on its
				// first typed-property read, here and everywhere else in PHP. That is not
				// what this gate was ever for: $section->get_id() a few lines up would fatal
				// on such a section first, identically on main, so no tools guard here ever
				// protected against it.
				//
				// The guard used to live here and NOT on the other consumer of the same
				// array (Woodev_REST_API_Settings_Page::run_tool()), which is the asymmetry
				// this closes: one guarantee per type, at the accessor that publishes it,
				// instead of each reader re-asking and one of them forgetting to.
				foreach ( $section->get_tools() as $tool ) {
					$entry['tools'][] = $tool->to_array();
				}
			}

			// Buttons beside single fields (Settings_Section::with_field_actions()).
			$entry['fields'] = self::add_field_actions( $entry['fields'], $section->get_field_actions() );

			// Buttons under an ordinary section's fields (Settings_Section::with_actions()); the tool descriptor
			// never carries its callback.
			$actions = $section->get_actions();
			if ( [] !== $actions ) {
				$entry['actions'] = array_map(
					static function ( $action ): array {
						return $action->to_array();
					},
					$actions
				);

				// Only a non-default layout is serialised, so a section that never asked for one keeps its schema as it was.
				if ( '' !== $section->get_actions_layout() ) {
					$entry['actions_layout'] = $section->get_actions_layout();
				}

				// Actions the client tucks into a collapsed block (Settings_Section::with_advanced_actions()); likewise opt-in.
				$advanced = $section->get_advanced_action_ids();
				if ( [] !== $advanced ) {
					foreach ( $entry['actions'] as $index => $action ) {
						if ( in_array( (string) ( $action['id'] ?? '' ), $advanced, true ) ) {
							$entry['actions'][ $index ]['advanced'] = true;
						}
					}

					$entry['advanced_actions_label'] = $section->get_advanced_actions_label();
				}
			}

			// A value to copy, drawn above the description (Settings_Section::with_copy_field()); only a section that asked for one carries it.
			if ( [] !== $section->get_copy_field() ) {
				$entry['copy_field'] = $section->get_copy_field();
			}

			// Titled cards gathering some of those fields and actions (Settings_Section::with_groups()).
			$groups = self::build_groups( $section, array_keys( $entry['fields'] ), array_column( $entry['actions'] ?? [], 'id' ), $handler, $help_topics );
			if ( [] !== $groups ) {
				$entry['groups'] = $groups;
			}

			// Drawn under its own heading, one after another on the tab (Settings_Section::stacked()).
			if ( $section->is_stacked() ) {
				$entry['stacked'] = true;

				if ( '' !== $section->get_subtitle() ) {
					$entry['subtitle'] = $section->get_subtitle();
				}
			}

			// One account's block: the client draws it as a tab named after the section (Settings_Section::account_tab()).
			if ( $section->is_account_tab() ) {
				$entry['account_tab'] = true;
			}

			if ( $section->is_connection() ) {
				$entry['is_connection'] = true;
				$entry['action_label']  = $section->get_action_label();
				// A composite implements the interface for every tab it serves, so the class says nothing
				// about THIS block: only the child that owns the block's settings can test it (#1028).
				$entry['supports_test'] = $handler instanceof Composite_Settings_Handler
					? $handler->supports_connection_test( $section->get_id() )
					: $handler instanceof \Woodev_Settings_Connection_Test;

				if ( [] !== $section->get_card() ) {
					$entry['card'] = $section->get_card();
				}

				if ( $handler instanceof \Woodev_Settings_Connection_Status ) {
					$status = $handler->get_connection_status( $section->get_id() );
					if ( null !== $status ) {
						$entry['status'] = $status->to_array();
					}
				}
			}

			$sections[] = $entry;
		}

		return $sections;
	}

	/**
	 * Puts each field action's descriptor on its field's schema; an action naming a field the section does not carry is ignored.
	 *
	 * @since 2.1.38
	 *
	 * @param array<string,array<string,mixed>>                                $fields  the section's field schemas, by setting id.
	 * @param array<string, \Woodev\Framework\Shipping\Settings\Shipping_Tool> $actions setting id => button.
	 * @return array<string,array<string,mixed>>
	 */
	private static function add_field_actions( array $fields, array $actions ): array {
		foreach ( array_intersect_key( $actions, $fields ) as $setting_id => $action ) {
			$fields[ $setting_id ]['action'] = $action->to_array();
		}

		return $fields;
	}

	/**
	 * Resolves a section's groups against what the section really declares.
	 *
	 * A group names its members by id; an id the section does not carry (a field the handler dropped, an
	 * action never registered) is ignored, and so is an id an earlier group already took — a field or action
	 * lives in ONE card. Members come out in the SECTION's order, not the order the group named them in, so
	 * the card reads like the ungrouped form would. A group left with no member is omitted.
	 *
	 * @since 2.0.2
	 *
	 * @param Settings_Section     $section    the section.
	 * @param string[]             $field_ids  ids of the section's fields in declaration order.
	 * @param string[]             $action_ids ids of the section's actions in declaration order.
	 * @param object|null          $handler    the tab's settings handler, asked about a table's check cells.
	 * @param array<string,string> $help_topics the owning plugin's help table, topic => URL.
	 * @return array<int,array<string,mixed>> each group with `id`, `title`, `description`, `notice`, `fields`, `actions` and, for a table group, `table`.
	 */
	private static function build_groups( Settings_Section $section, array $field_ids, array $action_ids, $handler = null, array $help_topics = [] ): array {
		$taken_fields  = [];
		$taken_actions = [];
		$resolved      = [];

		foreach ( $section->get_groups() as $group ) {
			$fields  = array_values( array_diff( array_intersect( $field_ids, $group->get_setting_ids() ), $taken_fields ) );
			$actions = array_values( array_diff( array_intersect( $action_ids, $group->get_action_ids() ), $taken_actions ) );

			if ( [] === $fields && [] === $actions ) {
				continue;
			}

			$taken_fields  = array_merge( $taken_fields, $fields );
			$taken_actions = array_merge( $taken_actions, $actions );
			$entry         = [
				'id'          => $group->get_id(),
				'title'       => $group->get_title(),
				'description' => wp_kses_post( $group->get_description() ),
				'notice'      => $group->get_notice(),
				'fields'      => $fields,
				'actions'     => $actions,
			];

			$help = Help_Links::resolve( $group->get_help(), $help_topics );
			if ( null !== $help ) {
				$entry['help'] = $help;
			}

			if ( '' !== $group->get_footnote() ) {
				$entry['footnote'] = wp_kses_post( $group->get_footnote() );
			}

			if ( null !== $group->get_table() ) {
				$entry['table'] = self::build_table( $group->get_table(), $field_ids, $handler );
			}

			$resolved[] = $entry;
		}

		return $resolved;
	}

	/**
	 * Resolves a group's table for the browser: columns, rows, and each cell with what the page cannot know itself.
	 *
	 * A field cell naming a field the section does not carry is dropped (the cell shows empty). A check cell is
	 * told whether the handler can test it and what the last check said, like a connection section's block.
	 *
	 * @since 2.0.26
	 *
	 * @param Settings_Table $table     the table.
	 * @param string[]       $field_ids ids of the section's fields.
	 * @param object|null    $handler   the tab's settings handler.
	 * @return array{row_title:string,columns:array<int,array{id:string,label:string,tooltip:string}>,rows:array<int,array<string,mixed>>}
	 */
	private static function build_table( Settings_Table $table, array $field_ids, $handler ): array {
		$columns = [];

		$tips = $table->get_column_tips();

		foreach ( $table->get_columns() as $column_id => $label ) {
			$columns[] = [
				'id'      => (string) $column_id,
				'label'   => $label,
				'tooltip' => $tips[ $column_id ] ?? '',
			];
		}

		$rows = [];

		foreach ( $table->get_rows() as $row ) {
			$cells = [];

			foreach ( $row['cells'] as $column_id => $cell ) {
				$cell = self::build_table_cell( $cell, $field_ids, $handler );

				if ( null !== $cell ) {
					$cells[ (string) $column_id ] = $cell;
				}
			}

			$entry = [
				'id'    => $row['id'],
				'label' => $row['label'],
				'cells' => (object) $cells,
			];

			if ( isset( $row['link'] ) ) {
				$entry['link'] = $row['link'];
			}

			$rows[] = $entry;
		}

		return [
			'row_title' => $table->get_row_title(),
			'columns'   => $columns,
			'rows'      => $rows,
		];
	}

	/**
	 * One table cell as the browser reads it.
	 *
	 * @since 2.0.26
	 *
	 * @param array<string,mixed> $cell      the cell.
	 * @param string[]            $field_ids ids of the section's fields.
	 * @param object|null         $handler   the tab's settings handler.
	 * @return array<string,mixed>|null Null for a field cell the section does not carry.
	 */
	private static function build_table_cell( array $cell, array $field_ids, $handler ): ?array {
		$type = $cell['type'] ?? '';

		if ( Settings_Table::CELL_FIELD === $type && ! in_array( $cell['setting'], $field_ids, true ) ) {
			return null;
		}

		if ( Settings_Table::CELL_CHECK !== $type ) {
			return $cell;
		}

		$cell['supports_test'] = $handler instanceof Composite_Settings_Handler
			? $handler->supports_connection_test( $cell['connection'] )
			: $handler instanceof \Woodev_Settings_Connection_Test;

		if ( $handler instanceof \Woodev_Settings_Connection_Status ) {
			$status = $handler->get_connection_status( $cell['connection'] );

			if ( null !== $status ) {
				$cell['status'] = $status->to_array();
			}
		}

		return $cell;
	}

	/**
	 * Registers a plugin that may contribute settings providers.
	 *
	 * Idempotent per plugin id; adds the shared admin/REST hooks exactly once.
	 *
	 * @since 2.0.2
	 *
	 * @param \Woodev_Plugin $plugin owning plugin.
	 * @return void
	 */
	public function register_plugin( $plugin ): void {
		$this->plugins[ $plugin->get_id() ] = $plugin;
		$this->tabs_cache                    = [];
		$this->entries_cache                 = null;
		$this->add_hooks();
	}

	/**
	 * Registers a framework-service provider (no owning plugin → neutral cap).
	 *
	 * @since 2.0.2
	 *
	 * @param Settings_Provider $provider service provider.
	 * @return void
	 */
	public function register_service( Settings_Provider $provider ): void {
		$this->services[ $provider->get_id() ] = $provider;
		$this->tabs_cache                       = [];
		$this->entries_cache                    = null;
		$this->add_hooks();
	}

	/**
	 * Adds the shared menu / REST / redirect hooks exactly once.
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function add_hooks(): void {
		if ( $this->hooked ) {
			return;
		}
		$this->hooked = true;

		add_action( 'admin_menu', [ $this, 'register_page' ], 40 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_embedded_assets' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect_legacy' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest' ], 5 );
	}

	/**
	 * Collects provider entries from registered plugins + services (memoized).
	 *
	 * @since 2.0.2
	 *
	 * @return array<int,array<string,mixed>> entries [ provider, is_woocommerce, placement, plugin ]. `placement` is the id of the
	 *                                        marketplace plugin whose own «Настройки» page shows the provider, null for the Woodev page.
	 */
	public function collect_entries(): array {
		if ( null !== $this->entries_cache ) {
			return $this->entries_cache;
		}

		$entries = [];

		foreach ( $this->plugins as $plugin ) {
			$is_wc     = $plugin instanceof \Woodev\Framework\Woocommerce_Plugin;
			$placement = $plugin instanceof Marketplace_Plugin ? $plugin->get_id() : null;

			foreach ( (array) $plugin->get_settings_providers() as $provider ) {
				if ( $provider instanceof Settings_Provider ) {
					$entries[] = [
						'provider'       => $provider,
						'is_woocommerce' => $is_wc,
						'placement'      => $placement,
						'plugin'         => $plugin,
					];
				}
			}
		}

		foreach ( $this->services as $provider ) {
			$entries[] = [
				'provider'       => $provider,
				'is_woocommerce' => false,
				'placement'      => null,
			];
		}

		$this->entries_cache = $entries;

		return $entries;
	}

	/**
	 * The entries one settings page shows: the Woodev page's (placement null) or a marketplace plugin's own.
	 *
	 * Placement only chooses WHERE a tab is listed. Reaching a provider by id (save, tools, the legacy redirect)
	 * goes through {@see self::collect_entries()} and its own capability, so a placement never grants access.
	 *
	 * @since 2.0.29
	 *
	 * @param string|null $placement Marketplace plugin id; null or '' for the Woodev page.
	 * @return array<int,array<string,mixed>>
	 */
	private function get_entries_for( ?string $placement ): array {
		$placement = '' === (string) $placement ? null : $placement;

		return array_values(
			array_filter(
				$this->collect_entries(),
				static function ( array $entry ) use ( $placement ): bool {
					return ( $entry['placement'] ?? null ) === $placement;
				}
			)
		);
	}

	/**
	 * Builds the request's tab list for the current user (memoized per placement).
	 *
	 * @since 2.0.2
	 * @since 2.0.29 Takes the placement; omitted, it lists the Woodev page's tabs only.
	 *
	 * @param string|null $placement Marketplace plugin id; null or '' for the Woodev page.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_tabs( ?string $placement = null ): array {
		$key = (string) $placement;

		if ( ! isset( $this->tabs_cache[ $key ] ) ) {
			$this->tabs_cache[ $key ] = $this->build_tabs(
				$this->get_entries_for( $placement ),
				static function ( string $cap ): bool {
					return current_user_can( $cap );
				}
			);
		}

		return $this->tabs_cache[ $key ];
	}

	/**
	 * Whether the Woodev page has at least one tab (regardless of current user). A marketplace plugin's
	 * providers do not count: they are listed on its own page, never here.
	 *
	 * @since 2.0.2
	 *
	 * @return bool
	 */
	public function has_providers(): bool {
		return ! empty( $this->get_entries_for( null ) );
	}

	/**
	 * Returns the page (submenu) capability: broadest reach among ALL tabs of the page.
	 *
	 * Uses the full provider set (not the current user's visible subset) so the
	 * submenu cap is stable across users.
	 *
	 * @since 2.0.2
	 * @since 2.0.29 Takes the placement; omitted, it is the Woodev page's.
	 *
	 * @param string|null $placement Marketplace plugin id; null or '' for the Woodev page.
	 * @return string
	 */
	public function get_page_capability( ?string $placement = null ): string {
		$caps = [];

		foreach ( $this->get_entries_for( $placement ) as $entry ) {
			$caps[] = self::resolve_capability(
				$entry['provider']->get_declared_capability(),
				! empty( $entry['is_woocommerce'] )
			);
		}

		return self::resolve_page_capability( $caps );
	}

	/**
	 * Returns the resolved capability for one provider id, or null if unknown.
	 *
	 * @since 2.0.2
	 *
	 * @param string $provider_id provider id.
	 * @return string|null
	 */
	public function get_provider_capability( string $provider_id ): ?string {
		foreach ( $this->collect_entries() as $entry ) {
			if ( $entry['provider']->get_id() === $provider_id ) {
				return self::resolve_capability(
					$entry['provider']->get_declared_capability(),
					! empty( $entry['is_woocommerce'] )
				);
			}
		}

		return null;
	}

	/**
	 * Returns the provider for one id, or null.
	 *
	 * @since 2.0.2
	 *
	 * @param string $provider_id provider id.
	 * @return Settings_Provider|null
	 */
	public function get_provider( string $provider_id ): ?Settings_Provider {
		foreach ( $this->collect_entries() as $entry ) {
			if ( $entry['provider']->get_id() === $provider_id ) {
				return $entry['provider'];
			}
		}

		return null;
	}

	/**
	 * Registers the Настройки submenu when ≥1 provider is present.
	 *
	 * @internal
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function register_page(): void {
		if ( ! $this->has_providers() ) {
			return;
		}

		$hook = add_submenu_page(
			'woodev',
			__( 'Настройки Woodev', 'woodev-plugin-framework' ),
			__( 'Настройки', 'woodev-plugin-framework' ),
			$this->get_page_capability(),
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);

		if ( $hook ) {
			add_action( "admin_print_scripts-{$hook}", [ $this, 'enqueue_assets' ] );
		}
	}

	/**
	 * Renders the React mount node.
	 *
	 * @internal
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function render_page(): void {
		echo '<div class="wrap woodev-settings-wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Настройки Woodev', 'woodev-plugin-framework' ) . '</h1>';
		echo '<hr class="wp-header-end">';
		echo '<div id="woodev-settings-app"></div>';
		echo '<noscript><p>' . esc_html__( 'Для страницы настроек нужен JavaScript. Включите его и обновите страницу.', 'woodev-plugin-framework' ) . '</p></noscript>';
		echo '</div>';
	}

	/**
	 * Enqueues the settings-page React bundle + inline bootstrap.
	 *
	 * Mirrors Woodev_Admin_Pages::load_licenses_page_scripts(). The schema is NOT
	 * inlined — the app fetches it from GET woodev/v1/settings (cap-filtered
	 * server-side).
	 *
	 * @internal
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		$this->enqueue_bundle( [] );
	}

	/**
	 * Enqueues the same bundle on the WooCommerce Admin screens when a marketplace plugin shows its settings there.
	 *
	 * The page is a wc-admin route, and wc-admin moves between its routes without a reload, so the bundle is loaded on every
	 * wc-admin screen (as the marketplace routing bundle is). It mounts nothing itself: the routing bundle asks it for
	 * the body of a `settings` page through the `woodev.marketplace.page_view` filter.
	 *
	 * @internal
	 *
	 * @since 2.0.29
	 *
	 * @return void
	 */
	public function enqueue_embedded_assets(): void {
		if ( ! $this->has_marketplace_placement() || ! function_exists( 'wc_admin_is_registered_page' ) || ! wc_admin_is_registered_page() ) {
			return;
		}

		// After the wc-admin shell, like the routing bundle, so the filter is registered before a page renders.
		$this->enqueue_bundle( [ 'wc-admin-app' ] );
	}

	/**
	 * Whether any provider is shown on a marketplace plugin's own page.
	 *
	 * @since 2.0.29
	 *
	 * @return bool
	 */
	private function has_marketplace_placement(): bool {
		foreach ( $this->collect_entries() as $entry ) {
			if ( null !== ( $entry['placement'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enqueues the bundle and its bootstrap global, for the Woodev page and for the marketplace pages alike.
	 *
	 * @since 2.0.29
	 *
	 * @param string[] $extra_dependencies Script handles to load before the bundle, besides its own.
	 * @return void
	 */
	private function enqueue_bundle( array $extra_dependencies ): void {
		$plugin = $this->get_asset_plugin();

		if ( ! $plugin ) {
			return;
		}

		$asset_file = $plugin->get_framework_path() . '/assets/build/settings-page/index.asset.php';

		if ( file_exists( $asset_file ) ) {
			$asset = include $asset_file;
		} else {
			error_log( sprintf( '[woodev] Settings page asset manifest missing: %s', $asset_file ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic for a missing build artifact.
			$asset = [
				'dependencies' => [],
				'version'      => $plugin->get_version(),
			];
		}

		$build_url     = $plugin->get_framework_assets_url() . '/build/settings-page';
		$style_path    = $plugin->get_framework_path() . '/assets/build/settings-page/style-index.css';
		$style_version = file_exists( $style_path ) ? (string) filemtime( $style_path ) : $asset['version'];

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'woodev-settings-page', $build_url . '/style-index.css', [ 'wp-components' ], $style_version );
		wp_enqueue_script( 'woodev-settings-page', $build_url . '/index.js', array_merge( $asset['dependencies'], $extra_dependencies ), $asset['version'], true );
		\Woodev\Framework\Handlers\Script_Translations::register( $plugin, 'woodev-settings-page' );

		wp_add_inline_script(
			'woodev-settings-page',
			'window.woodevSettings = ' . wp_json_encode(
				[
					'restRoot' => esc_url_raw( rest_url( \Woodev_REST_V1_Registrar::ROUTE_NAMESPACE . '/settings' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'adminUrl' => esc_url_raw( admin_url() ),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Returns any registered plugin to source framework asset paths/version from.
	 *
	 * @since 2.0.2
	 *
	 * @return \Woodev_Plugin|null
	 */
	private function get_asset_plugin() {
		$plugin = reset( $this->plugins );

		return false !== $plugin ? $plugin : null;
	}

	/**
	 * Redirects a provider's legacy settings URL to its new tab.
	 *
	 * MATCHES ON PARSED QUERY ARGUMENTS, NOT ON A SUBSTRING (issue #396). This used to ask
	 * `strpos( $request_uri, $legacy_page )`, with `$legacy_page` an arbitrary string supplied
	 * by the provider and `$request_uri` the whole URI including its query. Two things went
	 * wrong with that, and both are reachable with the shapes providers actually register:
	 *
	 * 1. A REDIRECT LOOP. A provider whose id appears inside its own legacy string — `cdek`
	 *    with `legacy_page` containing `cdek` — produces a target URL,
	 *    `admin.php?page=woodev-settings&tab=cdek`, that ALSO contains the needle. The next
	 *    request matched again, redirected again, and the tab became unreachable behind the
	 *    browser's "too many redirects".
	 * 2. THE WRONG PROVIDER'S TAB, or a page belonging to nobody here. `shipping` is a prefix
	 *    of `shipping-pro`, so the narrower provider's legacy page matched the broader one
	 *    first. And any unrelated admin URL merely CONTAINING the slug was hijacked —
	 *    `admin.php?page=wc-status&tab=logs&log_file=cdek-2026-08-20.log` is the card's own
	 *    example, and it is a real URL a merchant reaches by clicking a log file.
	 *
	 * The match is now: every argument the provider declared must be present in the request
	 * with the SAME value. Order-independent, extra request arguments are ignored (a legacy
	 * URL carrying `&paged=2` still redirects), and a value can no longer match a fragment of
	 * an unrelated one.
	 *
	 * The loop is closed from the other end too, and separately: a request already on
	 * {@see self::PAGE_SLUG} returns immediately. That is belt-and-braces rather than the
	 * fix — the argument match alone stops case 1 — but a redirect loop is the failure that
	 * locks a merchant out of the page entirely, so it is worth two guards.
	 *
	 * @internal
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function maybe_redirect_legacy(): void {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only URL routing, no state change.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( '' === $request_uri ) {
			return;
		}

		$request_args = self::parse_admin_query( (string) wp_parse_url( $request_uri, PHP_URL_QUERY ) );

		// Never redirect away from the destination — see the docblock's second guard. A marketplace plugin's tab
		// lands on a wc-admin route, so that is a destination too.
		if ( isset( $request_args['page'] ) && in_array( $request_args['page'], [ self::PAGE_SLUG, self::WC_ADMIN_PAGE ], true ) ) {
			return;
		}

		foreach ( $this->collect_entries() as $entry ) {
			$provider    = $entry['provider'];
			$legacy_page = $provider->get_legacy_page();

			if ( null === $legacy_page ) {
				continue;
			}

			$expected = self::parse_admin_query( $legacy_page );

			// A declaration that parses to nothing must never match everything.
			if ( [] === $expected ) {
				continue;
			}

			if ( ! self::query_matches( $request_args, $expected ) ) {
				continue;
			}

			$capability = self::resolve_capability( $provider->get_declared_capability(), ! empty( $entry['is_woocommerce'] ) );
			if ( ! current_user_can( $capability ) ) {
				continue;
			}

			$target = self::get_tab_url( $provider->get_id() );

			// A marketplace plugin whose menu was refused has no page to land on: leave the request alone.
			if ( '' === $target ) {
				continue;
			}

			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Parses an admin query string into `arg => value`.
	 *
	 * Handles the shape providers actually register, in which the leading segment is the PAGE
	 * VALUE with no `page=` in front of it — `wc-settings&tab=shipping&section=quarry` means
	 * `admin.php?page=wc-settings&tab=shipping&section=quarry`. Both the request side and the
	 * declaration side go through this one function, so the two cannot disagree about it.
	 *
	 * SPLIT BY HAND RATHER THAN THROUGH `parse_str()`, and that is not a stylistic choice —
	 * `parse_str()` LOSES information, and every loss here widens the match into a false
	 * positive. Found by a critic pass on the merged fix and reproduced:
	 *
	 * - It builds an ARRAY for `a[]=1`. Dropping the non-scalar (which the first version did)
	 *   removed `a` from the declaration entirely, so a request carrying no `a` at all matched
	 *   and redirected — measured: `wc-settings&tab=shipping&a[]=1` parsed to just
	 *   `page`+`tab`, and `page=wc-settings&tab=shipping` then matched it.
	 * - It NORMALISES keys, turning `.` and a space into `_`. So declaration `a.b=1` and
	 *   request `a%20b=1` both became `a_b=1` and matched, despite being different arguments.
	 *
	 * Splitting on `&` and the first `=`, then decoding each half, keeps the key verbatim and
	 * keeps an array-style argument as the literal key `a[]` — which then has to be present in
	 * the request to match, as the contract says. A repeated argument keeps its LAST value,
	 * which is what PHP does with a real query string, so the two sides still agree.
	 *
	 * @since 2.0.2
	 *
	 * @param string $query query string, with or without a leading `?`.
	 * @return array<string, string>
	 */
	private static function parse_admin_query( string $query ): array {
		$query = ltrim( $query, '?' );

		if ( '' === $query ) {
			return [];
		}

		$args = [];

		foreach ( explode( '&', $query ) as $index => $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			// The leading segment may be the page value with no `page=` in front of it.
			if ( 0 === $index && false === strpos( $segment, '=' ) ) {
				$segment = 'page=' . $segment;
			}

			$parts = explode( '=', $segment, 2 );
			$key   = rawurldecode( $parts[0] );

			// A repeated argument keeps the LAST value, which is what PHP itself does with a
			// real query string, so the declaration and the request agree about it.
			$args[ $key ] = isset( $parts[1] ) ? rawurldecode( str_replace( '+', ' ', $parts[1] ) ) : '';
		}

		return $args;
	}

	/**
	 * Whether every declared argument is present in the request with the same value.
	 *
	 * SUBSET, not equality: a legacy URL carrying extra arguments the provider never declared
	 * (`&paged=2`, `&_wpnonce=…`) is still that legacy page and must still redirect.
	 *
	 * @since 2.0.2
	 *
	 * @param array<string, string> $request  parsed request arguments.
	 * @param array<string, string> $expected parsed declaration.
	 * @return bool
	 */
	private static function query_matches( array $request, array $expected ): bool {
		foreach ( $expected as $key => $value ) {
			if ( ! isset( $request[ $key ] ) || $request[ $key ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Registers the aggregated REST controller through the woodev/v1 registrar.
	 *
	 * @internal
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function register_rest(): void {
		$plugin = $this->get_asset_plugin();

		if ( ! $plugin ) {
			return;
		}

		if ( ! class_exists( 'Woodev_REST_API_Settings_Page' ) ) {
			require_once $plugin->get_framework_path() . '/rest-api/controllers/class-rest-api-settings-page.php';
		}

		\Woodev_REST_V1_Registrar::register_controller( new \Woodev_REST_API_Settings_Page( $this ) );
	}

	/**
	 * Resets registration state. Test-only.
	 *
	 * @internal
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function reset_for_tests(): void {
		// Remove the hooks add_hooks() registered so a fresh register_plugin()
		// does not double-bind register_page() (which would duplicate the submenu).
		remove_action( 'admin_menu', [ $this, 'register_page' ], 40 );
		remove_action( 'admin_enqueue_scripts', [ $this, 'enqueue_embedded_assets' ] );
		remove_action( 'admin_init', [ $this, 'maybe_redirect_legacy' ] );
		remove_action( 'rest_api_init', [ $this, 'register_rest' ], 5 );

		$this->plugins       = [];
		$this->services      = [];
		$this->tabs_cache    = [];
		$this->entries_cache = null;
		$this->hooked        = false;
	}
}
