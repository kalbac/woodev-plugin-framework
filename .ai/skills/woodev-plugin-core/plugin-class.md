# The plugin class — bases, overrides, lifecycle of a request

Source of truth: `woodev/class-plugin.php` (`Woodev_Plugin`), `woodev/class-woocommerce-plugin.php`
(`Woocommerce_Plugin`), `woodev/shipping-method/class-shipping-plugin.php`,
`woodev/payment-gateway/class-payment-gateway-plugin.php`. Rule table:
`docs-internal/AGENT-RULES.md` → Rule 2. Where each responsibility lives:
`docs-internal/wiki/architecture.md`. Worked examples:
`tests/_fixtures/woodev-test-plugin/woodev-test-plugin.php` (plain WordPress),
`tests/_fixtures/woodev-realistic-shipping-plugin/includes/class-realistic-shipping-plugin.php`
(shipping), `tests/_fixtures/woodev-realistic-payment-plugin/includes/class-realistic-payment-plugin.php`.

## Required

A concrete plugin class:

- `extends` the right base ([SKILL.md](SKILL.md) table). Declare `protected static $instance` with a public
  static `instance()` (`return self::$instance ??= new self();`) — recommended, not required: the resolver
  calls `main_class::instance()` when it exists and falls back to `new $main_class()` otherwise, but
  `Woodev_Plugin_Bootstrap::get_active_plugin_instances()` (the installed-plugins badge) only sees plugins
  that have an accessor, and a second `new` would build every subsystem twice.
- calls `parent::__construct( string $id, string $version, array $args = [] )`. `$id` MUST equal the
  `plugin_id` of the loader definition. `$args`: `text_domain` (string) and `dependencies` (see below).
- implements `protected function get_file()` — the full path of the plugin ENTRY file (not the class
  file; it feeds `plugin_basename()`, the plugin-action link, the deactivation hook and
  `get_plugin_path()`). When the class lives in `includes/`, return the constant the entry file defines.
- implements `public function get_plugin_name()` — the localised display name.

Do NOT override `get_download_id()` — it reads the loader definition. Do not override `add_hooks()` (it
is private).

## What the base constructor builds, in order

`Woodev_Plugin::__construct()` runs: `includes()` → `init_dependencies()` → `init_admin_message_handler()`
→ `init_admin_notice_handler()` (+ contract check) → `init_license_handler()` (+ contract check) →
`init_hook_deprecator()` → `init_lifecycle_handler()` (+ contract check) → `init_translation_handler()` →
`init_cron_handler()` → `init_rest_api_handler()` → `init_setup_wizard_handler()` →
`init_competitor_handler()` → `init_settings_page()` → `load_admin_pages()` → `add_hooks()`.
`Woocommerce_Plugin::__construct()` then adds `init_blocks_handler()` and `register_woocommerce_hooks()`.

**An override of an `init_*` method must assign the property the base would have assigned** — it
REPLACES the default, it does not extend it. The three enforced ones (admin notice handler, license,
lifecycle) are dereferenced without a null check 17 / 13 / 2 times; if your override leaves them unset,
the framework reports `_doing_it_wrong()` under `WP_DEBUG` and builds a default. The base methods are
`protected`: keep that visibility in an override. Call `parent::` when you only want to add.

| To customise | Override |
|---|---|
| Install/upgrade routines | `init_lifecycle_handler()` → `$this->lifecycle_handler = new My_Lifecycle( $this );` — [lifecycle.md](lifecycle.md) |
| Settings tabs | `get_settings_providers()` (public) — [settings.md](settings.md) |
| An onboarding wizard | `build_setup_wizard_handler()` (return a `Setup_Wizard` subclass or `null`) — [settings.md](settings.md) |
| A custom REST handler | `init_rest_api_handler()` |
| Deprecated hooks of YOUR plugin | `get_deprecated_hooks()` — format in its docblock; the framework's own are internal |
| A plugin sold without a license | `is_need_license()` returning `false` (presentation hint only; enforcement is server-signed) |
| Admin plugin-settings detection | `is_plugin_settings()` |

Two hook callbacks the constructor does NOT call but WordPress does: `init_plugin()` on
`plugins_loaded` priority 15 and `init_admin()` on `admin_init` priority 0 (both public, empty in the
base). Put "after WordPress/WooCommerce is ready" wiring there, not in the constructor — WooCommerce
order and product classes are not guaranteed to exist when the bootstrap builds your plugin (the
realistic fixture registers its demo seeder on `admin_init` for exactly this reason).

## Dependencies

`$args['dependencies']` takes `php_extensions`, `php_functions` and `php_settings` arrays; the
`Woodev_Plugin_Dependencies` handler (`woodev/class-woodev-plugin-dependencies.php`) adds admin notices
for what is missing (`php_functions` is checked with `function_exists()`). Do not declare `memory_limit` in
`php_settings`: an unlimited `-1` is compared as a number and reported as too low (#1316). Do not declare `ext-mbstring` and then rely on it silently — see
[traps.md](traps.md).

## HPOS and Blocks compatibility

Declared in the LOADER DEFINITION's `supported_features` ([loading.md](loading.md)):

```php
'supported_features' => [
    'hpos'   => true,
    'blocks' => [ 'cart' => true, 'checkout' => true ],
],
```

- `Woodev_Plugin_Bootstrap::register_loader_definition()` hooks the WooCommerce compatibility
  declaration early from this array. Declaring it from the plugin class is too late for
  `before_woocommerce_init`.
- `Woocommerce_Plugin` reads the SAME array back from the definition: `is_hpos_compatible()` is true
  only when `hpos` is `true` AND WooCommerce is ≥ 7.6; `get_supported_features()` returns it. A
  constructor-supplied `supported_features` that disagrees with the definition triggers
  `_doing_it_wrong()` and the definition wins.
- Defaults: `hpos` false; `blocks.cart`/`blocks.checkout` false, except `true` when the definition has
  `'type' => 'shipping'`.
- Never declare `hpos => true` and then read or write orders through `get_post_meta()`; use the `WC_Order`
  API or `Woodev_Order_Compatibility` (`woodev/compatibility/class-order-compatibility.php`). Gotchas
  `hpos-order-meta-safety`, `a-row-rebuilt-after-an-action-is-stale-only-on-the-legacy-cpt-store`.
- `Woodev_Blocks_Handler` (`woodev/handlers/blocks-handler.php`) reads `get_supported_features()` and
  shows the admin notices about an incompatible Cart/Checkout block. `Woodev_Plugin::get_blocks_handler()` returns `?Woodev_Blocks_Handler`: it is `null` for a pure-WordPress
  plugin (only `Woocommerce_Plugin` builds one), so null-check it (the typed-property `TypeError` of
  gotcha `blocks-handler-typed-property-trap` is resolved, the lesson stands: a base-class property
  initialised only by a subclass must be nullable).

## Your own browser assets: `get_assets_suffix()`

The framework ships each hand-written css/js with a minified `name.min.js` / `name.min.css` sibling and
loads it unless `SCRIPT_DEBUG` is on. If your plugin does the same for ITS assets, ask the base class for
the suffix instead of spelling `.min`:
`$this->get_plugin_url() . '/assets/js/my-script' . Woodev_Plugin::get_assets_suffix() . '.js'`
(static, so it also works from a static hook; `''` under `SCRIPT_DEBUG`, `'.min'` otherwise — `WP_DEBUG`
alone does not switch, like WooCommerce). Ship BOTH files and make your build write the sibling; the
framework's own pair is built by `scripts/build-min-assets.mjs`. Cache-busting is a separate method:
`get_assets_version()` returns `time()` under `SCRIPT_DEBUG` or `WP_DEBUG` and the plugin version otherwise.
Framework bundles under `woodev/assets/build/` and the framework's own files are not yours to suffix.

## Hooks the plugin class should and should not register

- Register request-scoped wiring in `init_plugin()` / `init_admin()` or in your own handler's constructor.
- The base already registers: `plugins_loaded` (init_plugin), `admin_init` (init_admin), `init`
  (updater), `wp_enqueue_scripts` / `admin_enqueue_scripts`, `admin_notices`, the "Configure"
  plugin-action link, and API-request logging. Do not re-register them.
- A hook registered as `[ $this, 'method' ]` from an object each plugin builds fires ONCE PER PLUGIN
  (WordPress keys callbacks by `spl_object_hash()`); a framework-wide or site-wide hook should be a
  static callback. Gotcha `a-hook-registered-from-a-per-plugin-object-fires-once-per-plugin`.
- If you replace a framework handler, keep the override chain intact: a handler that self-registers its
  hook can silently disable a subclass override (gotcha `handler-extraction-must-preserve-override-chain`).
- Name hook callback methods `handle_{hook_name}` and mark them `@internal`
  (`.ai/skills/woodev-framework-backend-dev/hooks.md`).

## A marketplace adapter: its wording and its capabilities

For a `Marketplace_Plugin`; the full design is `docs-internal/wiki/marketplace-admin.md`, «Wording and the catalogue of a second
marketplace» (#2009).

- **Your word for a posting.** The framework's order screens, «Аналитика» and the account deletion say «отправление». A
  marketplace with another word implements `Settings\Posting_Wording` on its **settings descriptor** and returns a
  `Settings\Posting_Noun` (`woodev/marketplace/settings/class-posting-noun.php`). All seven forms are required, translated in
  your text domain, lower case; the noun must be **neuter and inanimate** («сборочное задание»), a masculine or feminine word
  reads wrong in the framework's sentences.

```php
public function posting_noun(): Posting_Noun {
    return new Posting_Noun(
        [
            'one'        => __( 'сборочное задание', 'my-plugin' ),
            'of_one'     => __( 'сборочного задания', 'my-plugin' ),
            'to_one'     => __( 'сборочному заданию', 'my-plugin' ),
            'with_one'   => __( 'со сборочным заданием', 'my-plugin' ),   // with the preposition
            'many'       => __( 'сборочные задания', 'my-plugin' ),
            'of_many'    => __( 'сборочных заданий', 'my-plugin' ),
            'about_many' => __( 'о сборочных заданиях', 'my-plugin' ),    // with the preposition
        ]
    );
}
```

- **Catalogue and import are two capabilities** (`woodev/marketplace/capabilities/class-capability.php`).
  `Capability::CATALOG`: export, linking, the cabinet's cards and the catalogue refresh. `Capability::IMPORT_PRODUCTS`: cards
  become shop products through a `Flows\Card_Importer` (it implies a catalogue). A plugin with a catalogue and no import
  declares `CATALOG` only.
- **Several credential IDs can identify the same seller** (#2321). Keep the credential ID in `Credential_Fields`. Declare
  `Capability::CONFIRMED_SELLER_ID` and pass the seller's positive integer ID from the authenticated account response as
  the fifth argument of a successful `Health_Result`. Framework 2.1.56 checks ownership when saving the complete credential
  set, and stores `seller_id` alongside it. Require a Framework version containing this contract before enabling the adapter.
- **Custom listing terminology** comes from `Listing_Wording` on the settings descriptor. Return a
  `Listing_Noun` with the translated lower-case forms. Include prepositions in `with_one` and `about_one`.
  Warehouse wording follows `Capability::NO_WAREHOUSES` independently (#2108).
- **A marketplace that announces no cards** returns `[]` from `Card_Importer::import_event_types()`; the account settings then
  offer no «Импортировать новые карточки автоматически» switch.
- `order_source()` and `card_exporter()` are deprecated and never called: throw a `\LogicException`.
- **«Экспортировать» right after «Сбросить состояние».** While an export task is open the products table refuses its cards,
  a reset one too. If your `submit()` itself forgets what you still waited for of a reset card, let your `Card_Lifecycle` also
  implement the marker `Flows\Releases_Reset_Imports` (`woodev/marketplace/flows/interface-releases-reset-imports.php`): the
  reset then closes the card's open import items. Do not declare it if a second send could collide with the first. Since
  2.1.45 it also leaves a waiting row of «Товары сайта» usable (no veil, a working checkbox, its own «Сбросить состояние»
  button). Since 2.1.46 the reset retires the `sync_state` rows of a link it takes to `unlinked` (since 2.1.49 not of a created card, which stays linked), as «Снять связь» does. The send history stays: a
  card without identifiers keeps its article, and the next export asks `Article_Keyed_Lifecycle::find_cards()` for it
  before creating it again.
- **«Сбросить состояние» keeps a created card linked.** Since 2.1.49 a card that was created on the marketplace (`is_created`)
  goes back to `created` with its article and identifiers, so the next export updates the same card; an archived card stays archived; any other card goes to
  `unlinked`. Its confirmations show no stock warning, so a `Detach_Warning` is worded for «Снять связь» alone.
- **A long hint of a seller action field.** Declare it with `'help_collapsed' => true` on the `Seller_Action_Field`
  (`woodev/marketplace/admin/order/class-seller-action-field.php`, framework 2.1.45): the dialog folds it under «Подробнее»
  instead of printing it whole. An older framework ignores the key.
- **Results that arrive on the marketplace's own clock.** An open export task is polled every minute for ten minutes, then
  every five. Let your `Card_Lifecycle` implement `Flows\Import_Poll_Schedule`
  (`woodev/marketplace/flows/interface-import-poll-schedule.php`, framework 2.1.36) to name one slow interval, and fire
  `do_action( 'woodev_{plugin id}_import_results_arrived', $account_id )` once new results are stored. The signal does not cut
  short a task's wait after a failure or a throttle. Fire it for results of finished tasks too: a link a deadline failed
  (`task_expired`, `card_not_created`) is then asked about again and moves to its real state, so your `read_import*()` and
  `read_cards()` must answer for such a link after the deadline (#2097). One signal reaches 50 finished tasks at most, so
  keep signalling as results keep arriving; a task is read at most hourly, and five failed reads in a row end its late reads.

## A marketplace adapter: report completion and price reconciliation

Call `Feed_Export_Gateway::observe_import_report()` after persisting verified report observations,
including a same-ID transition to success with identical rows. With `Tracks_Feed_Exposure` and
a price sender, get a target from the gateway's `price_reconciliation()` before reading the
remote price. Correlate the report and row to the target's current offer version and card.
Queue the original target after a verified mismatch. Recording the same value through ordinary
`Price_Intents::record_for_link()` coalesces with an already accepted price. The adapter owns
the schedule, report identity and ordering, remote read and price comparison. [Framework API](../../../docs-internal/wiki/marketplace-admin.md#report-completion-and-corrective-price-sends-2354)

## A marketplace adapter: a notification handler whose account is busy

A `Jobs\Event_Handler` of your own that writes under the account claim (`Wpdb_Account_Store::claim()`) can find it held by the
reconcile or a flush. Throw `Jobs\Account_Busy` (framework 2.1.39, `woodev/marketplace/jobs/class-account-busy.php`): the event
waits `Job_Gate::BUSY_DELAY` without spending one of its five attempts, until it is 30 minutes old; after that it fails like any
other. Do not return a text (the event would be done and lost), do not throw a plain exception (a long reconcile would use up the
attempts) and never update the events table yourself.

```php
$token = $this->accounts->claim( $account->id(), Job_Gate::CLAIM_TTL );

if ( null === $token ) {
    throw new Account_Busy( 'The stock change waits for the account.' );
}
```

## A marketplace adapter: a send that may outlast the account claim

For an export whose own reads, waits or several write requests may take longer than the account claim
(`Jobs\Job_Gate::CLAIM_TTL`, 120 s); the full design is `docs-internal/wiki/marketplace-admin.md`, «The run's claim handed to
the export gateway» (#2054). Framework 2.1.29 — require it before you declare the interface, an older copy has no such class.

- Your `Export_Gateway` also implements `Flows\Receives_Export_Claim`
  (`woodev/marketplace/flows/interface-receives-export-claim.php`). The `export_batch` job calls
  `receive_export_claim( $account, $hold )` once per run, before `build_item()` and `submit()`. Keep `$hold`, replacing the
  one before; send nothing from there.
- Call `$hold()` between your remote calls and right before each write. It extends this run's claim and throws
  `Jobs\Claim_Lost` when the claim is no longer yours.
- Let `Claim_Lost` through as it is: no `catch ( \Throwable $e )` around it that swallows it or wraps it in your API
  exception. The job then leaves the task and links alone and the recovery sweep queues the links again.
- **Do not read the claim token from the account row** to prove the claim yourself: by your first card the row may hold another
  run's token, and the paused run acts under it.

```php
public function receive_export_claim( Account $account, callable $hold ): void {
	$this->hold = $hold;
}

public function submit( Account $account, array $items, string $context ): string {
	call_user_func( $this->hold ); // Throws once another run owns the account.
	$this->upload_media( $account, $items ); // Slow: may outlast the claim.

	call_user_func( $this->hold ); // Right before the write.

	return $this->api->send_cards( $account, $items ); // The remote task id.
}
```

## A marketplace adapter: one price for several links

For a marketplace whose price belongs to a card and not to a size; the full design is `docs-internal/wiki/marketplace-admin.md`,
«One price for several links: price groups» (#2001).

- Implement `Price\Price_Grouping` **on your `Price_Pusher`** (`woodev/marketplace/price/interface-price-grouping.php`):
  `price_group_id_name()` names the identifier in the links' `remote_ids` that ties a group, `allows_member_prices()` says from
  stored facts whether the group may carry different prices.
- `submit()` then gets whole groups: also sizes the marketplace already holds, possibly more lines than your price batch (split
  them yourself if your endpoint needs it). Answer every line, even when the marketplace answers once per card.
- Do not pick or average differing prices. The framework holds such a group and tells the merchant why.
- A refused or quarantined price is not sent again until it changes: with one price per group the framework also turns down the
  same price of the group's other links; with size prices it leaves the refused link out of the call. Do not expect it back.

## A marketplace adapter: versioned single orders

Use `Registry_Order_Writer::upsert_versioned( $dto, $map )` for single purchases only when the source provides a verified,
strictly increasing snapshot instant in `Order_DTO` dates as `updated_at`. An older or equal instant is a no-op. Use the same
entry point for all writers of the purchase and skip or retry a versioned snapshot with a missing instant. Keep the account
in the order identity clauses for account-local purchase keys. Without a verified source, continue to use `upsert()`.
Use the same primary WordPress MySQLi connection for the registry and WooCommerce store. A custom store must implement
`Versioned_Order_Store` and prevent an interrupted query from being replayed after its claim is lost.
See the [versioned import contract](../../../docs-internal/wiki/marketplace-admin.md#versioned-single-order-imports-2348).

## A marketplace adapter: grouped orders and their units

For a marketplace where one cart is several remote orders (one per piece of goods); the full design is
`docs-internal/wiki/marketplace-admin.md`, «Order units and partial cancellation» (#2004).

- Write every remote order with `Order_Writer::upsert_member()` (`woodev/marketplace/orders/class-registry-order-writer.php`),
  one line per order, a cancelled one included: the framework keeps one item per live unit, takes a cancelled unit out, returns
  its stock once, records it on the order and sends its stock again. Do none of this yourself.
- When one poll brings several units of one cart, write them in ONE call: `Group_Order_Writer::upsert_members()`
  (`woodev/marketplace/orders/interface-group-order-writer.php`, framework 2.1.30) when the writer implements it, the per-member
  loop only as the fallback for an older framework. Member by member, a new cart takes its first real status on the first unit,
  and WooCommerce's «New order» e-mail lists one item of many (#2081). The batch keeps every per-member rule: arrival order,
  staleness, cancellation, and the delivery of the last accepted member that carries any.
- Declare the marker `Admin\Order\Unit_Orders` on the adapter (`woodev/marketplace/admin/order/interface-unit-orders.php`),
  or the «Заказы» table cannot open an order into its units.
- Give each `Posting_Unit` the member's external id; read the stored units with `Flows\Order_Units::of()`. Another id and the
  buttons appear on a row of their own, away from the goods.
- A unit sold by a key the merchant must not see needs `Flows\Sellable_Units` on the adapter: the screens read the article
  through it.

## A marketplace adapter: orders the seller delivers

For a marketplace where the shop ships some orders itself; the full design is `docs-internal/wiki/marketplace-admin.md`, «Orders
the seller delivers» (#2007). Framework 2.1.29.

- Put `Orders\Seller_Delivery` on **every** DTO of such an order (`Order_DTO::with_delivery()`), status refreshes included, with
  what you know so far; an empty value means «not told yet». Without it the order is treated as marketplace-delivered and
  `buyer()` overwrites its fields on each refresh.
- Bring the phone to the form carriers take (`+7…`) **before** you build the delivery: the framework writes it as given. A number
  that needs an extension carries it in `with_phone()`; other numbers go to `with_other_phone()`, never into the phone field.
- Name the scheme with `Order_DTO::with_scheme()` and declare `Admin\Order\Delivery_Schemes` (`code => name`); with two or more
  schemes «Заказы» gets the column and filter.
- Give the paid delivery of the cart with `with_price()` in the order's currency (another currency is not written), the buyer's
  untouched data with `with_payload()`, and the sentence for a missing address with `with_address_note()`.
- Read the recipient, phone and address from the **order** (`get_shipping_*`): the merchant may have corrected them. The
  coordinates, the chosen day and the extension come from `Flows\Seller_Order::delivery()`.
- Never write your own shipping line for the marketplace's delivery price, and never touch a line another writer added.
- The merchant cannot change the shipping method on such an order's screen (items stay locked); the delivery wizard does (#2010).
- **A limit to state in the plugin's own docs** (waived for 1.0 by the coordinator, 28.11.2026): the buyer has no e-mail, and
  WordPress' export tool finds a person by e-mail or username, so it cannot identify the buyer of such an order. Export and erase
  requests reach it only if somebody added an e-mail. Without one, «Remove personal data» of the orders list (a WooCommerce
  setting) and WooCommerce's clean-up of old orders erase the data; nothing exports it.
- A linked line of a unit is shown under the shop product's name; the `Order_Line` name you give is for a line the shop has not
  linked, so give the marketplace's title there when it has one, not the article.
- Hide the item meta you write in `write_line_meta()` with `woocommerce_hidden_order_itemmeta`: the order screen shows keys that
  start with `_` too (gotcha `wc-order-screen-shows-underscore-item-meta`). The framework hides its own.

## A marketplace adapter: what the screens learn from optional parts

For a `Marketplace_Plugin`; the full design is `docs-internal/wiki/marketplace-admin.md`, «What the screens learn from optional
parts» (#2058). Both interfaces exist from framework 2.1.28 — require it before you declare them.

- **No archive of cards:** your `Stock_Rules` implements `Sync\Archiveless_Stock_Rules`
  (`woodev/marketplace/sync/interface-archiveless-stock-rules.php`, no method). The products table, the product tab and the
  variations then offer no «Архивировать». `archive()` still answers true: it runs after the zero stock of a removed product.
  From 2.1.37 the link is then left as it was (not «В архиве»): a product restored from the trash sells again, a permanently
  deleted one lets go of its link, and «Товары сайта» offers no empty «В архиве» view (#2030). Where the marketplace is
  the stock master, a restored product takes the cabinet's zero until stock is set in the cabinet.
- **A key with part of its rights:** your `Credential_Health` implements `Account\Credential_Limits`
  (`woodev/marketplace/account/interface-credential-limits.php`). `has_limits()` reads the stored credentials only — no remote
  call, the settings screen asks on every load. Say what does not work in the `ok` result's message; the line is then a warning.
- **The check runs on «Сохранить»** for an enabled account with no stored result (a new one, new credentials). Do not tell the
  merchant that the button is the only way to connect.
- **Price and stock on the cards table** come from the rows of your `Flows\Card_List_Source` (`price`, `stock`); the framework
  asks no other method. An absent key shows «—».

- **Local file page (2.1.62):** when opting in via `Admin\Pages\Feed\Local_Feed_Page`, keep `get_job_write_gate()` and its returned
  callback local and read-only. The page uses the policy on GET to disable write actions, so the callback must read existing
  state without refreshing credentials, scheduling work, or provisioning storage.
- **Local-only catalogue (2.1.66):** an adapter that stages XML locally implements `Feed\Local_Feed_Publication` and uses
  standard plugin registration with a `Feed_Export_Gateway`. The file row and the ready XML track local publication. The
  link's remote card state still requires marketplace evidence. See [the publication contract](../../../docs-internal/wiki/marketplace-admin.md#local-publication-without-marketplace-jobs-2377).

## Subclassing traps that fatal at declaration time

- A base constructor that ASSIGNS a property the subclass set BEFORE calling `parent::__construct()`
  discards the subclass's value silently, with no error — the live case is a shipping method's
  `supports` list. Do not set base-owned state ahead of the parent call; use the documented route for
  that property (the shipping skill names it). Gotcha
  `a-base-constructor-that-assigns-what-the-subclass-just-set`.
- Overriding a `final` base method, narrowing visibility, a `static` mismatch, or an omitted return type
  where the base declares one all fatal at CLASS DECLARATION — before WordPress boots, invisible to a
  mocked suite. Run `npm run probe:signature` against your class and its base before shipping
  (`docs-internal/migration/signature-probe.md`, gotcha `a-stricter-base-class-fatals-on-signatures`).

## Related

- [SKILL.md](SKILL.md), [lifecycle.md](lifecycle.md), [services.md](services.md)
