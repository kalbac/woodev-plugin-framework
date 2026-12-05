---
title: "Tabs, sections & cards"
description: Organise a settings page into tabs, sections and cards.
---

In this page you will learn how a plugin's settings tab is organised: one **tab** per provider, **sections** inside the tab, and titled **cards** (groups) inside a section. It ends with a complete example of a tab with two sections and grouped cards.

## The building blocks

```text
Tab         "My Carrier"                    one Settings_Provider
├─ Section  "General"                       Settings_Section::create()
│  ├─ Card  "Account"                       Settings_Group
│  └─ Card  "Notifications"                 Settings_Group
├─ Section  "Orders"                        Settings_Section::create()
│  └─ Card  "Statuses"                      fields and a button
└─ Section  "Connection"                    Settings_Section::create_connection()
```

| Level | Class | Created with |
|---|---|---|
| Tab | `\Woodev\Framework\Settings\Settings_Provider` | `Settings_Provider::create_with_sections()` |
| Section | `\Woodev\Framework\Settings\Settings_Section` | `create()`, `create_connection()` or `create_tools()` |
| Card | `\Woodev\Framework\Settings\Settings_Group` | `Settings_Group::create()`, then `with_fields()` and `with_actions()` |

A section holds **setting ids**. The fields themselves stay on your handler, so values, validation and the save button work the same whatever the layout.

## A tab

`Settings_Provider::create_with_sections( $id, $label, $handler, $args, ...$sections )` builds one tab.

| Parameter | Meaning |
|---|---|
| `$id` | The tab id, used in the page address (`&tab=my-carrier`). It must be unique. Leave it empty to use the handler's id. |
| `$label` | The text on the tab. |
| `$handler` | Your `Woodev_Abstract_Settings` subclass. Return the same object every time. |
| `$args` | Optional: `capability`, `legacy_page`. See the [Settings overview](../overview/#who-can-open-a-tab). |
| `...$sections` | The sections, in the order they appear. |

Pass the sections as arguments, not as an array. A value that is not a `Settings_Section` then raises a `TypeError` at your call, instead of a section silently going missing. A tab with no sections at all is valid.

## The three kinds of section

The kinds are mutually exclusive, so each has its own constructor.

| Constructor | Use it for |
|---|---|
| `Settings_Section::create( $id, $label, $setting_ids, $description )` | A labelled group of fields. This is the usual kind. |
| `Settings_Section::create_connection( $id, $label, $setting_ids, $action_label, $description )` | Credentials plus one button that checks or establishes a connection. See [Connection tests](../connection-tests/). The id list may be empty. |
| `Settings_Section::create_tools( $id, $label, $tools, $description )` | A block of action buttons with no fields. It takes `Settings_Action` descriptors. |

Things to remember:

- **An empty id list means no fields.** `create( 'general', 'General', [] )` is a section without fields, not a section with all of them.
- The `$description` is shown under the section's heading. It may contain links and basic HTML; everything else is removed.
- Section ids must be unique within a tab.

## Ordering

Order comes from the order you write things in:

- **Tabs** appear in the order the plugins register, and a plugin's own tabs in the order `get_settings_providers()` returns them.
- **Sections** appear in the order you pass them to `create_with_sections()`.
- **Fields** appear in the order of the id list of their section.
- **Cards** appear where the first field of the card sits in that list. A card with no fields comes after all the fields.

Inside a card the fields follow the section's order, whatever order the card names them in. Fields that no card names are drawn as usual, in their place.

## Cards

A card is a titled box that gathers related fields and buttons.

```php
<?php
$account = \Woodev\Framework\Settings\Settings_Group::create(
	'account',
	__( 'Account', 'my-carrier' ),
	__( 'Where to find these values: your carrier account.', 'my-carrier' )
)->with_fields( [ 'mode', 'api_key' ] );
```

`Settings_Group` is immutable: every `with_*()` method returns a copy, so chain them or assign the result.

| Method | Effect |
|---|---|
| `Settings_Group::create( $id, $title, $description )` | An empty card. The id must be unique within its section. The description is optional and may contain basic HTML. |
| `with_fields( array $setting_ids )` | The fields in the card. |
| `with_actions( array $action_ids )` | The section's buttons that sit in the card, in one row with one shared result line. |
| `with_notice( string $notice )` | A plain-text line shown once under the card's buttons. |
| `with_table( Settings_Table $table )` | Draws the card's fields as a table with one row per item instead of one labelled row each. See [Fields table](#fields-table). |

A field or button belongs to **one** card. If two cards name it, the first card keeps it. An id the section does not declare is ignored, and a card left with nothing in it is not shown.

Attach cards to a section with `with_groups()`. Like the card methods it returns a copy, and it only works on an ordinary section; on a connection or tools section it is ignored with a developer notice.

### Fields table

A card can draw its fields as a table with one row per thing and one column per property — for example one row per delivery service with its status, API key, daily limit and a «Проверить» button. The rows are fixed: the plugin declares them, the merchant never adds or removes one (for that, use a [records table](/settings/typed-settings/#records-table)). The table is only a layout. Its cells name the section's own fields, so values, validation, masked secrets and the single «Сохранить» stay with the section.

`Settings_Table::create( $row_title, $columns )` takes the header of the first column (it holds each row's label) and the other columns as `id => header`; an empty header is a column with no title, for buttons. `with_row( $id, $label, $cells )` adds a row, with one cell per column id:

| Cell | Shows |
|---|---|
| `Settings_Table::field( $setting_id, $prefix = '' )` | The field's own control, without its label. The optional prefix is a short text before it. A `tooltip` on the field's control shows as the standard «?» tip icon beside the input. |
| `Settings_Table::text( $text, $tone = '' )` | A line of text; the tone `ok` makes it green. |
| `Settings_Table::status()` | The state of the row's check: «Не подключён» until every field the check reads is filled, «Ошибка» when the last check failed, «Подключён» otherwise. |
| `Settings_Table::check( $connection_id, $setting_ids, $label )` | A button that runs the handler's connection test and shows the answer under the row until the page is reloaded or a field the check reads is edited. |
| `$table->with_row_link( $row_id, $url, $label )` | Call it after `with_row()`: a small «opens in a new tab» icon beside the row label that links to the page where the merchant gets what the row needs (an API key). `$label` is the icon's accessible name and should say it opens in a new tab. A non-http(s) or empty URL and an unknown row id are ignored. |

```php
<?php
$table = Settings_Table::create( 'Сервис', [ 'status' => 'Статус', 'key' => 'Ключ API', 'limit' => 'Лимит в сутки', 'check' => '' ] )
	->with_row(
		'mapbox',
		'Mapbox',
		[
			'status' => Settings_Table::status(),
			'key'    => Settings_Table::field( 'mapbox_key' ),
			'limit'  => Settings_Table::field( 'mapbox_limit' ),
			'check'  => Settings_Table::check( 'mapbox', [ 'mapbox_key' ], 'Проверить' ),
		]
	);

$section = Settings_Section::create( 'services', 'Сервисы', [ 'mapbox_key', 'mapbox_limit' ] )
	->with_groups( [ Settings_Group::create( 'services', 'Сервисы' )->with_table( $table ) ] );
```

### Help tips in a table

A cell holds the control alone, so help goes in tips, which are the same «?» icon the other settings use and show on hover and on keyboard focus:

- **A column tip** explains what applies to the whole column. `$table->with_column_tip( 'limit', 'How many requests a day …' )` puts the icon beside that column's header. An unknown column id is ignored and an empty text removes the tip.
- **A cell tip** explains one field, such as the road coefficient. Give the field's control a `tooltip` (`register_control( $id, $type, [ 'tooltip' => '…' ] )`) and the icon appears beside its input without changing the input's width or left edge. The field's `description` is not shown in a table cell; a tip is plain text, one or two short sentences.

The check works like a connection section's button: the settings handler implements `Woodev_Settings_Connection_Test` and receives `$connection_id` with the typed-but-unsaved values of the fields listed in `check()`; a handler that also implements `Woodev_Settings_Connection_Status` supplies the answer the row's status cell follows on load (a remembered failure keeps the status «Ошибка»). The message line under the row is drawn only for a check the merchant ran in the current page view; a reload shows the status alone. A field cell that names a field the section does not declare is left empty.

### Buttons under the fields

`with_actions()` on a section adds buttons below its fields, for a one-off job such as «Update statuses now». Each button is a `Settings_Action` descriptor and its callback returns a `Settings_Action_Result`. Both are available since framework `%%FRAMEWORK_VERSION%%`; `Shipping_Tool` and `Tool_Result`, the names shipping plugins use, extend them and are accepted too.

```php
<?php
\Woodev\Framework\Settings\Settings_Action::create(
	'sync_now',
	__( 'Update statuses', 'my-carrier' ),
	__( 'Fetches the latest status of every open shipment.', 'my-carrier' ),
	__( 'Update now', 'my-carrier' ),
	static function ( array $input ): \Woodev\Framework\Settings\Settings_Action_Result {
		return \Woodev\Framework\Settings\Settings_Action_Result::success( __( 'Statuses updated.', 'my-carrier' ) );
	}
);
```

The arguments are, in order: an id (unique within the tab), a title, a description, the button label and the callback. Two optional arguments follow: `$disabled` to show the button but refuse the action, and `$status_text` for the reason or a live status.

### A button beside one field

`with_field_actions()` puts a button to the right of a single field, for a job that belongs to that field — typically «refresh the list» beside a select. Available since framework `%%FRAMEWORK_VERSION%%`. It takes a map of `setting id => Settings_Action`:

```php
<?php
use Woodev\Framework\Settings\Settings_Action;
use Woodev\Framework\Settings\Settings_Action_Result;

$refresh = Settings_Action::create(
	'refresh_points',
	__( 'Pickup points', 'my-carrier' ),
	__( 'Loads the list of pickup points again.', 'my-carrier' ),
	__( 'Refresh list', 'my-carrier' ),
	function ( array $input ): Settings_Action_Result {
		// Fetch and store the new list first: the next request must offer the same options, or saving one is refused.
		$points = $this->reload_points(); // value => label, or a list of [ 'value' => …, 'label' => … ].

		return Settings_Action_Result::success( __( 'The list is up to date.', 'my-carrier' ) )->with_options( $points );
	}
);

Settings_Section::create( 'orders', __( 'Orders', 'my-carrier' ), [ 'drop_off_point' ] )
	->with_field_actions( [ 'drop_off_point' => $refresh ] );
```

- `Settings_Action_Result::with_options()` replaces the field's list on the page at once, without a reload. The list must be complete. It is applied after a successful run only.
- The field's value and every unsaved edit on the page stay as they were.
- The callback works with the **saved** settings, not with what is typed on the page. If it needs credentials that are not saved yet, create the tool disabled and say why in `$status_text`.
- The button is drawn for a field that has a label beside its control. A toggle, a [fields table](#fields-table) and a connection section draw none, and a tool with a selector is refused.
- The message of the result is shown under the field; the tool's description is the button's accessible description, and its title is not shown.
- Tool ids must be unique within the tab, across `with_actions()` and `with_field_actions()`.

A field of a card works the same way: declare the action on the section and name the field in the card.

## Help links

Any field, section, card or marketplace page can end with a «Learn more…» link to an article in your documentation. Available since framework `%%FRAMEWORK_VERSION%%`. The code names a **topic**; the address lives in **one table** on your plugin class, so moving an article is a one-line edit.

```php
// 1. The table: topic => absolute URL, with the anchor of the section.
public function get_help_topics(): array {
	return [
		'api-key'         => 'https://example.com/docs/my-carrier/#api-key',
		'orders'          => 'https://example.com/docs/my-carrier/orders/',
		'orders-problems' => 'https://example.com/docs/my-carrier/orders/#common-problems',
	];
}

// 2. A field, a section and a card name a topic.
$this->register_control( 'api_key', \Woodev_Control::TYPE_PASSWORD, [ 'help' => 'api-key' ] );

Settings_Section::create( 'orders', __( 'Orders', 'my-carrier' ), [ 'default_status' ] )
	->with_help( [ 'topic' => 'orders', 'text' => Help_Links::TEXT_HOW_TO_SET_UP ] );

Settings_Group::create( 'statuses', __( 'Statuses', 'my-carrier' ) )
	->with_fields( [ 'default_status' ] )
	->with_help( 'orders-problems' );
```

A marketplace page takes the same key in its descriptor: `'help' => 'orders'`.

The link opens in a new tab. Its wording is one of four fixed variants, so every plugin reads the same:

| `text` | The merchant reads |
|---|---|
| `Help_Links::TEXT_HOW_IT_WORKS` (default) | Learn more about how it works |
| `Help_Links::TEXT_HOW_TO_SET_UP` | Learn more about how to set it up |
| `Help_Links::TEXT_WHY_NEEDED` | Learn more about what it is for |
| `Help_Links::TEXT_TROUBLESHOOTING` | What to do if it does not work |

A topic missing from the table draws no link, so a typo never shows a dead one. Check your declarations in a unit test with `Help_Links::missing_topics( $declared_topics, $plugin->get_help_topics() )`, and before a release run `wp woodev help-links check`: it requests every address in the table and fails on anything that is not a 2xx or 3xx answer.

Errors and notes the framework draws itself link to the «Common problems» section of your article. Add the topic to the table and the link appears; leave it out and nothing is drawn:

| Where | Topic |
|---|---|
| Errors and warnings on a marketplace page (records, mappings, tools, diagnostics, action dialogs) | `<page slug>-problems`, for example `products-problems`; a page descriptor can name another with `'problems' => 'my-topic'` |
| The state notes of the «Notifications» tab | `notifications-problems` |

## A complete tab

The example below is a tab for My Carrier with two sections. The first has two cards. The second has one card that holds a field and a button.

`my-carrier/includes/class-my-carrier-plugin.php` (only the settings part)

```php
<?php
defined( 'ABSPATH' ) || exit;

use Woodev\Framework\Settings\Settings_Group;
use Woodev\Framework\Settings\Settings_Provider;
use Woodev\Framework\Settings\Settings_Action;
use Woodev\Framework\Settings\Settings_Action_Result;
use Woodev\Framework\Settings\Settings_Section;

final class My_Carrier_Plugin extends \Woodev\Framework\Woocommerce_Plugin {

	/**
	 * The single instance.
	 *
	 * @var My_Carrier_Plugin|null
	 */
	protected static $instance;

	/**
	 * The settings handler, built on first use.
	 *
	 * @var My_Carrier_Settings|null
	 */
	private $settings_handler;

	/**
	 * Gets the settings handler. Always returns the same object.
	 *
	 * @return My_Carrier_Settings
	 */
	public function get_settings_handler() {
		if ( null === $this->settings_handler ) {
			$this->settings_handler = new My_Carrier_Settings( $this->get_id() );
		}

		return $this->settings_handler;
	}

	/**
	 * Returns the tab this plugin adds to «Woodev → Настройки».
	 *
	 * @return Settings_Provider[]
	 */
	public function get_settings_providers(): array {

		$general = Settings_Section::create(
			'general',
			__( 'General', 'my-carrier' ),
			[ 'mode', 'api_key', 'notify', 'notify_email' ],
			__( 'The basics of the integration.', 'my-carrier' )
		)->with_groups(
			[
				Settings_Group::create( 'account', __( 'Account', 'my-carrier' ) )
					->with_fields( [ 'mode', 'api_key' ] ),
				Settings_Group::create(
					'notifications',
					__( 'Notifications', 'my-carrier' ),
					__( 'Who hears about a shipment, and when.', 'my-carrier' )
				)->with_fields( [ 'notify', 'notify_email' ] ),
			]
		);

		$orders = Settings_Section::create(
			'orders',
			__( 'Orders', 'my-carrier' ),
			[ 'default_status' ]
		)->with_actions(
			[
				Settings_Action::create(
					'sync_now',
					__( 'Update statuses', 'my-carrier' ),
					__( 'Fetches the latest status of every open shipment.', 'my-carrier' ),
					__( 'Update now', 'my-carrier' ),
					static function ( array $input ): Settings_Action_Result {
						return Settings_Action_Result::success( __( 'Statuses updated.', 'my-carrier' ) );
					}
				),
			]
		)->with_groups(
			[
				Settings_Group::create( 'statuses', __( 'Statuses', 'my-carrier' ) )
					->with_fields( [ 'default_status' ] )
					->with_actions( [ 'sync_now' ] )
					->with_notice( __( 'Statuses are also updated every hour.', 'my-carrier' ) ),
			]
		);

		return [
			Settings_Provider::create_with_sections(
				'my-carrier',
				__( 'My Carrier', 'my-carrier' ),
				$this->get_settings_handler(),
				[],
				$general,
				$orders
			),
		];
	}
}
```

The handler behind it declares the five settings. Each id in a section list must exist here.

`my-carrier/includes/class-my-carrier-settings.php`

```php
<?php
defined( 'ABSPATH' ) || exit;

class My_Carrier_Settings extends \Woodev_Abstract_Settings {

	/**
	 * Declares the settings and their controls.
	 *
	 * @return void
	 */
	protected function register_settings(): void {

		$this->register_setting(
			'mode',
			\Woodev_Setting::TYPE_STRING,
			[
				'name'    => __( 'Mode', 'my-carrier' ),
				'options' => [
					'test' => __( 'Test', 'my-carrier' ),
					'live' => __( 'Live', 'my-carrier' ),
				],
				'default' => 'test',
			]
		);
		$this->register_control( 'mode', \Woodev_Control::TYPE_SELECT );

		$this->register_setting(
			'api_key',
			\Woodev_Setting::TYPE_STRING,
			[
				'name'      => __( 'API key', 'my-carrier' ),
				'required'  => true,
				'sensitive' => true,
			]
		);
		$this->register_control( 'api_key', \Woodev_Control::TYPE_PASSWORD );

		$this->register_setting(
			'notify',
			\Woodev_Setting::TYPE_BOOLEAN,
			[
				'name'    => __( 'Notify customers', 'my-carrier' ),
				'default' => true,
			]
		);
		$this->register_control( 'notify', \Woodev_Control::TYPE_TOGGLE );

		$this->register_setting(
			'notify_email',
			\Woodev_Setting::TYPE_EMAIL,
			[
				'name'    => __( 'Sender address', 'my-carrier' ),
				'show_if' => [
					'setting' => 'notify',
					'value'   => true,
				],
			]
		);
		$this->register_control( 'notify_email', \Woodev_Control::TYPE_EMAIL );

		$this->register_setting(
			'default_status',
			\Woodev_Setting::TYPE_STRING,
			[
				'name'    => __( 'Status after handover', 'my-carrier' ),
				'options' => [
					'wc-processing' => __( 'Processing', 'my-carrier' ),
					'wc-completed'  => __( 'Completed', 'my-carrier' ),
				],
				'default' => 'wc-processing',
			]
		);
		$this->register_control( 'default_status', \Woodev_Control::TYPE_SELECT );
	}
}
```

The merchant sees one tab «My Carrier» with two sections. «General» shows the cards «Account» and «Notifications»; «Orders» shows the card «Statuses» with one field, a button and a short notice.

:::note
Add a `create_connection()` section to the same tab for a block that checks the credentials. It is a section of its own and cannot sit inside a card. [Connection tests](../connection-tests/) shows how.
:::
