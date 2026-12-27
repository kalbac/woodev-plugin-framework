---
name: woodev-plugin-core
description: Load before writing or changing ANY plugin that runs on Woodev Framework v2 (shipping, payment or plain WordPress/WooCommerce) — the entry file and loader definition, the plugin class, lifecycle and upgrades, settings, licensing, i18n, testing and the traps that already cost us time. For plugin AUTHORS who consume the framework, not for developing the framework itself (that is `woodev-framework-backend-dev`).
---

# Woodev Plugin Core — building a plugin on Framework v2

This skill is for the author of a plugin that BUNDLES the framework (`woodev/` inside the plugin).
It covers what every plugin needs. A shipping plugin loads
[../woodev-shipping-plugin/SKILL.md](../woodev-shipping-plugin/SKILL.md) on top of this one.

**Where paths point.** `woodev/…` is the framework copy bundled inside your plugin (the same files in
the framework repository). `docs-internal/…`, `tests/…`, `.ai/…` and `AGENTS.md` are in the framework
REPOSITORY (`kalbac/woodev-plugin-framework`) — read them there; they are not shipped in your plugin.

## Ground rules

1. **Read the code first.** The public site (`website/`) is updated per release and may lag;
   the source of truth is `woodev/` (symbol names are cited below; line numbers rot).
2. **Never invent an API.** Every class, method, filter and option named in this skill exists in
   `woodev/` today. If you need something not named here, `rg` the framework first; if it is not
   there, it does not exist — do not write the call, ask the operator.
3. **Never `require` framework internals by path.** The framework resolves its own classes
   (`Woodev_Framework_Autoloader` + `woodev/class-map.php`); a plugin declares its type by what its
   class `extends`.
4. **Internal APIs may change; installed-site data never does** (ADR-005,
   `docs-internal/AGENT-RULES.md` → Rule 0). Option keys, hook names, shipping/gateway method ids,
   instance setting keys, cron hooks, REST namespaces, admin slugs, meta keys, license option names —
   preserve byte-for-byte. See [lifecycle.md](lifecycle.md).
5. **Style:** WordPress Coding Standards, `snake_case` methods/hooks, short array syntax `[]` only,
   type declarations on every parameter and return, docblocks (`@since`, `@param`, `@return`) on
   every public/protected method, pure methods `static`. New classes are namespaced; do not copy
   the legacy global `Woodev_*` shape.
6. **Imports:** Group file-level class imports from the same namespace in one statement; keep `use function` and `use const` separate. Example: `use Woodev\Edostavka\Api\{Cdek_Api_Client, Cdek_Api_Exception};`

## The map

| You need to… | Where | Detail |
|---|---|---|
| Register the plugin, bundle the framework, survive multi-version | entry file, `Woodev_Loader::register()` | [loading.md](loading.md) |
| Write the main plugin class, override subsystems, declare HPOS/blocks | `Woodev_Plugin` → `Woocommerce_Plugin` | [plugin-class.md](plugin-class.md) |
| Install/upgrade routines, migrate a v1 plugin's data | `Woodev_Lifecycle` | [lifecycle.md](lifecycle.md) |
| Add settings (typed API, sections, connection test, wizard) | `Settings_Provider`, `Woodev_Abstract_Settings` | [settings.md](settings.md) |
| Licensing, error reporting, REST, logging, notices, i18n | subsystems on the base class | [services.md](services.md) |
| Lay out the plugin, write unit/integration tests | `tests/_fixtures/*` as worked examples | [layout-and-testing.md](layout-and-testing.md) |
| Avoid the known traps | `docs-internal/gotchas/*` | [traps.md](traps.md) |

## Which base class

The type is the `extends` — never a flag, never a `capabilities` array.

| Plugin | Extend | File |
|---|---|---|
| Pure WordPress | `Woodev_Plugin` | `woodev/class-plugin.php` |
| WooCommerce (no shipping/payment) | `\Woodev\Framework\Woocommerce_Plugin` | `woodev/class-woocommerce-plugin.php` |
| Payment gateway | `Woodev_Payment_Gateway_Plugin` (already a `Woocommerce_Plugin`) | `woodev/payment-gateway/class-payment-gateway-plugin.php` |
| Shipping | `\Woodev\Framework\Shipping\Shipping_Plugin` (already a `Woocommerce_Plugin`) | `woodev/shipping-method/class-shipping-plugin.php` |

`Woodev_Plugin` is platform-neutral by design (no WooCommerce or HPOS methods). Anything that touches
WooCommerce — logging through the WC logger, HPOS declaration, Blocks handler — comes from
`Woocommerce_Plugin`.

## The five-minute path to a loading plugin

1. Bundle the framework: copy the framework's `woodev/` directory into the plugin root as `woodev/`
   (the framework's release ZIP `woodev-plugin-framework-<version>.zip` is the artifact; see
   [loading.md](loading.md)).
2. Entry file `my-plugin.php`: define constants, `require_once __DIR__ . '/woodev/loader.php'`, call
   `Woodev_Loader::register( __FILE__, [ …literals only… ] )`. Exact shape and every definition
   field: [loading.md](loading.md).
3. A main class `extends` the right base (table above) with a static `instance()` accessor (recommended: the resolver falls back to `new` without one); its constructor
   calls `parent::__construct( $id, $version, [ 'text_domain' => … ] )`; it implements the abstract
   `get_file()` and `get_plugin_name()`. See [plugin-class.md](plugin-class.md).
4. A `Woodev_Lifecycle` subclass for install/upgrade, wired by overriding `init_lifecycle_handler()`.
   See [lifecycle.md](lifecycle.md).
5. Settings through `get_settings_providers()` — on `Woodev → Настройки` by default (payment and
   marketplace plugins differ). See [settings.md](settings.md).
6. Tests: unit with Brain Monkey/Mockery, one integration test that boots the REAL entry path.
   See [layout-and-testing.md](layout-and-testing.md).

## Settings controls

Textarea height is an optional `register_control()` argument: use
`$this->register_control( 'address', \Woodev_Control::TYPE_TEXTAREA, [ 'rows' => 3 ] );`
for a three-line address field. `rows` is a positive integer, applies only to textarea controls,
and travels through `Field_Schema` to the React settings page and wizard. Omit it to keep the
existing renderer default; nonpositive values also use that default. The separate classic helper
accepts the row count as its third argument: `textarea( $id, $classes, 3 )`, with 10 rows when omitted.
For the rest of the settings API, read [settings.md](settings.md).

## Hard rules (each one cost a session)

- **A loader definition holds literals only.** No framework class constant (not even
  `Framework_Plugin_Loader_Definition::PLATFORM_WOOCOMMERCE`) — PHP builds the array before
  `register()` loads the autoloader, so it is a fatal on the plugin's first line. Write `'woocommerce'`.
  Gotcha `docs-internal/gotchas/a-loader-definition-cannot-use-a-framework-class-constant.md`.
- **Always set `framework_version` AND `backwards_compatible`.** Without the second, a too-old plugin
  is never quarantined. `framework_version` is the version you bundle; `backwards_compatible` is the
  oldest framework version THE COPY YOU BUNDLE can still serve. Only the winning (highest) copy's value
  is read (`Framework_Resolver::load_plugins()`): every plugin whose `framework_version` is below it is
  skipped with a notice. Raise it only when your bundled copy really breaks older plugins.
- **`download_id` is the license identity.** It is a positive integer (the EDD product id on
  woodev.ru) and two plugins sharing one is an author error: the second is quarantined and, in admin,
  deactivated. Do not override `Woodev_Plugin::get_download_id()` — it reads the loader definition.
- **HPOS and blocks compatibility are declared in the LOADER DEFINITION** (`supported_features`), not in
  the constructor. The loader definition is authoritative; a conflicting constructor value only raises
  `_doing_it_wrong()`. Never touch order data with `get_post_meta()` — use
  `Woodev_Order_Compatibility` or the `WC_Order` object.
- **Settings live on `woodev-settings`** (`Woodev → Настройки`) by default, reached through
  `Woodev_Plugin::get_settings_providers()`. A payment gateway's settings stay in the payment method
  itself (`woodev-settings` only for extra non-gateway options); a marketplace plugin keeps them on its
  own page. The WooCommerce → Integrations tab is allowed in exceptional cases (none yet; bring the case
  to the operator) through `Shipping_Plugin::get_integration_handler()`. Outside the marketplace layer,
  do not build your own top-level settings page. Name the location in every worker brief.
- **Three subsystems are enforced:** the admin-notice handler, the license and the lifecycle handler. A
  subclass that overrides their `init_*` method without building the object gets `_doing_it_wrong()`
  under `WP_DEBUG` and a default instead — do not return `null`.
- **A hook registered as `[ $this, … ]` from an object every plugin builds fires once per plugin.**
  Shared (per-site) hooks belong in a static callback. Gotcha
  `docs-internal/gotchas/a-hook-registered-from-a-per-plugin-object-fires-once-per-plugin.md`.
- **Merchant-facing copy:** label = short essence (2–3 words); help goes to `tooltip` (and `description`
  only when it must be unmissable or copyable); never the words «чекаут» or «фреймворк».
  `docs-internal/AGENT-RULES.md` → Rules 10a–10c.
- **i18n msgid language is decided by who reads the string.** Storefront → English msgid, Russian from
  the catalogue; admin → Russian msgid is fine; logs/exceptions → plain strings, no `__()`.
  Resolve labels and milestone keys at display time; a JIT path alone cannot merge a stale external pack (#1361, [services.md](services.md#internationalisation)).
  `AGENTS.md` → Conventions → «Translatable strings». Details in [services.md](services.md).
  **The Russian must actually exist:** a plugin with storefront strings ships `languages/{domain}-ru_RU.po/.mo`
  AND a unit test that every English storefront msgid has a Russian entry (Yandex shipped with no `languages/`
  at all until the operator's visual pass). Text the framework renders from your data counts as storefront text.
- **Error reporting needs YOUR OWN DSN, one per plugin:** an entry-file `add_filter( 'woodev_error_reporting_dsn',
  …, 10, 2 )` that answers for your plugin id only and returns `$dsn` for every other. Without it nothing from your
  plugin is queued or sent (and if no plugin has a DSN the consent checkbox is not offered at all). [services.md](services.md#error-reporting).
- **A paid plugin is gated on the server-signed licence claim** (`is_license_in_force()`): no claim means no
  checkout rates and no carrier actions, a local flag cannot change that, and your integration fixtures need a
  signed in-force claim. [services.md](services.md#licensing-and-updates).

## Before you hand work back

- `npm run probe:signature` (a PHP class repointed at a stricter framework base fatals at DECLARATION,
  and a mocked unit suite cannot see it — `docs-internal/migration/signature-probe.md`).
- A real-entry-path test (a plugin entry that goes through `Woodev_Loader::register()`), not only
  `register_loader_definition()` called by a test — see
  `tests/_fixtures/woodev-entry-path-fixture/` and `tests/unit/LoaderEntryPathTest.php`.
- The data-preservation checklist for a migrated plugin is verified (see [lifecycle.md](lifecycle.md)).
- A v1 rewrite declares every public v1 hook it no longer fires in `get_deprecated_hooks()`, pinned by a unit test
  ([lifecycle.md](lifecycle.md) rule 3) — Yandex and Russian Post 2.0.x shipped without it and a shop's 1C exchange broke silently.
- The plugin has a Russian catalogue plus its storefront-translation test, an error-reporting DSN filter, a unit
  bootstrap that defines every WordPress time constant, and CI pinned to a reviewed framework SHA
  ([layout-and-testing.md](layout-and-testing.md#ci-of-a-plugin-repo)).
- Help links are by topic, never by address: `get_help_topics()` is the plugin's one table, fields/sections/groups/pages declare `help`, a unit test runs `Help_Links::missing_topics()` over every declaration, and `wp woodev help-links check` is green before the release ([settings.md](settings.md)).
- A marketplace job on `Account_Job` takes the third retry argument `put_offs` (carry it in the job args like the attempt) and calls `made_progress()` when its saved state advanced — otherwise a sustained 429 never gives up, or a long walk with intermittent 429s is cut at the ceiling (#1835; `woodev/marketplace/jobs/class-account-job.php`).
- A marketplace plugin gives its own word for a posting (`Posting_Wording` on the settings descriptor, a neuter noun), declares `Capability::CATALOG` for its catalogue and `IMPORT_PRODUCTS` only for card import, and returns `[]` from `import_event_types()` when no cards are announced ([plugin-class.md](plugin-class.md#a-marketplace-adapter-its-wording-and-its-capabilities); `woodev/marketplace/settings/class-posting-noun.php`, `capabilities/class-capability.php`).
- A marketplace that issues multiple credential IDs for a seller opts into `Capability::CONFIRMED_SELLER_ID` and returns the seller ID in the authenticated `Health_Result` ([plugin-class.md](plugin-class.md#a-marketplace-adapter-its-wording-and-its-capabilities), #2321).
- A local feed with account conditions for first export implements `Feed\Feed_Admission`. Return a merchant-facing reason or `null` from the account's stored state. The same read-only decision covers manual, bulk, automatic and queued first admissions ([marketplace admin](../../../docs-internal/wiki/marketplace-admin.md#first-admission-to-a-local-feed-2380), #2380).
- A marketplace that keeps one price for several links (a price per card, not per size) puts `Price\Price_Grouping` on its price pusher: the call then carries whole groups, may exceed `price_batch()`, and every line must be answered; differing prices are held by the framework, never picked or averaged ([plugin-class.md](plugin-class.md#a-marketplace-adapter-one-price-for-several-links); `woodev/marketplace/price/interface-price-grouping.php`).
- A marketplace adapter that forgets a reset card's pending write at its next `submit()` declares `Flows\Releases_Reset_Imports` on its `Card_Lifecycle` — without it «Экспортировать» refuses the reset card until the old export task ends ([plugin-class.md](plugin-class.md#a-marketplace-adapter-its-wording-and-its-capabilities); `woodev/marketplace/flows/interface-releases-reset-imports.php`).
- «Сбросить состояние» keeps a card that was created on the marketplace linked (`created`, with its article and identifiers; only «Снять связь» cuts a link) and takes every other card to `unlinked`; it shows no stock warning, and on a `Releases_Reset_Imports` marketplace retires the `sync_state` rows only of the links it unlinks and keeps the send history ([plugin-class.md](plugin-class.md#a-marketplace-adapter-its-wording-and-its-capabilities))
- A marketplace tool may show its last run on the card with `Tool::with_last_run()` (framework 2.1.39): the callback returns `{time, outcome}` or null from data the plugin stored itself, runs on every page read and so never calls the marketplace; one that throws only loses its line (`woodev/marketplace/admin/pages/tools/class-tool.php`, `class-tool-catalogue.php`).
- A marketplace whose import results arrive on its own clock declares `Flows\Import_Poll_Schedule` on its `Card_Lifecycle` and fires `woodev_{plugin id}_import_results_arrived( $account_id )` when they are stored — otherwise every open task polls every five minutes until its deadline ([plugin-class.md](plugin-class.md#a-marketplace-adapter-its-wording-and-its-capabilities); `woodev/marketplace/flows/interface-import-poll-schedule.php`).
- A tracked XML adapter observes terminal report success even when the report rows are unchanged. For a corroborated price discrepancy, capture and queue a reconciliation target ([plugin-class.md](plugin-class.md#a-marketplace-adapter-report-completion-and-price-reconciliation), #2354).
- A marketplace adapter whose `submit()` may outlast the 120 s account claim (waits, reads, several writes) implements `Flows\Receives_Export_Claim` and calls the handed `$hold` between remote calls and right before each write — never reads the claim token from the account row, never catches or wraps `Claim_Lost`; framework 2.1.29 ([plugin-class.md](plugin-class.md#a-marketplace-adapter-a-send-that-may-outlast-the-account-claim); `woodev/marketplace/flows/interface-receives-export-claim.php`).
- A marketplace with a verified, strictly increasing purchase snapshot instant can write single orders with `Registry_Order_Writer::upsert_versioned()` and DTO `updated_at` ([plugin-class.md](plugin-class.md#a-marketplace-adapter-versioned-single-orders)).
- A marketplace of grouped orders writes each piece with `upsert_member()` — a whole cart one poll brought in ONE `Group_Order_Writer::upsert_members()` call when the writer implements it (framework 2.1.30), else «New order» lists one item of many (#2081) — declares `Admin\Order\Unit_Orders` and uses the member's external id as the `Posting_Unit` id ([plugin-class.md](plugin-class.md#a-marketplace-adapter-grouped-orders-and-their-units); `woodev/marketplace/flows/class-order-units.php`, `orders/interface-group-order-writer.php`).
- A marketplace whose seller delivers some orders puts `Seller_Delivery` on every DTO of such an order (with the phone already in the form carriers take), names the scheme with `Order_DTO::with_scheme()` and declares `Admin\Order\Delivery_Schemes`; the order's recipient, phone and address are then the merchant's once changed, so read them from the order, not from the marketplace data ([plugin-class.md](plugin-class.md#a-marketplace-adapter-orders-the-seller-delivers); `woodev/marketplace/orders/class-seller-delivery.php`, `flows/class-seller-order.php`).
- A marketplace whose seller-delivered orders go with a delivery plugin declares `Admin\Order\Carrier_Actions` (the action ids of «handed over», «delivered», «returned»): the framework sends them with no input and repeats any call that throws, so answer a refusal the marketplace will give again per unit, answer «the buyer's code is needed» with `Seller_Unit_Result::code_required()` (also for a refusal of the whole request), and list the hand-over in a `Posting_Unit` only while the unit can still be handed over (a delivery waits until every unit that lists it is in an offering status) ([wiki](../../../docs-internal/wiki/marketplace-admin.md#the-delivery-service-of-a-seller-delivered-order-2008); `woodev/marketplace/admin/order/interface-carrier-actions.php`, `flows/class-carrier-bridge.php`).
- A marketplace with no archive of cards implements `Sync\Archiveless_Stock_Rules` on its stock rules (else «Архивировать» is offered and does nothing), one whose key may be accepted with part of its rights implements `Account\Credential_Limits` on its credential check (else the limits are shown green, as success), and card list rows carry `price` and `stock` when the marketplace says them (else both columns are dashes) ([plugin-class.md](plugin-class.md#a-marketplace-adapter-what-the-screens-learn-from-optional-parts); `woodev/marketplace/sync/interface-archiveless-stock-rules.php`, `account/interface-credential-limits.php`, `flows/interface-card-list-source.php`).
- A marketplace plugin that reads `Data\Wpdb_Link_Store` itself catches `Persistence_Exception` on every screen and hook: since framework 2.1.31 a refused read throws instead of answering empty. `offers_of_product()` alone still answers `[]`, for a shop page; code that records or moves something asks `offers_of_product_or_fail()` (#2111; `woodev/marketplace/data/class-wpdb-link-store.php`).
- A marketplace notification handler that finds the account claim held throws `Jobs\Account_Busy` (framework 2.1.39) — a plain exception spends the event's five attempts while a long job runs ([plugin-class.md](plugin-class.md#a-marketplace-adapter-a-notification-handler-whose-account-is-busy); `woodev/marketplace/jobs/class-account-busy.php`).
- A marketplace plugin never prints `getMessage()` of a caught `\Throwable` to a merchant: use `Data\Persistence_Exception::reason_for_merchant( $e )` and log the failure. Since framework 2.1.32 every store failure that quotes the database is that class, `Stock_Intents::record_stock()`, `record_archive()` and the ledgers included (#2113; `woodev/marketplace/data/class-persistence-exception.php`).
- A marketplace refusal never reaches the browser as a 5xx, whose body a proxy may replace: your `Cancel_Refused` / `Seller_Action_Refused` / `Shipment_Refused` may say 502, but the order screen's AJAX and the shipment document download answer 422 (assert 502 on the exception, 422 on the wire), and «Сопоставление» and the shipment service answer 422 only when your `error_classifier()` knows the throw, the request was sent and the consequence is not `RETRY` — otherwise 502 (#2063, #2077; `woodev/marketplace/admin/order/class-cancel-ajax.php`, `class-seller-action-runner.php`, `admin/pages/mappings/class-mappings-controller.php`, `flows/class-shipment-service.php`). The shipments tables and dialogs answer a refusal's sentence as 409, the shipping dialog's lists included. A shipment write frees its claim only on your `Shipment_Refused`, a throttle or an unsent request — a classified refusal holds it for an hour, so throw `Shipment_Refused` only when no request of the method changed anything.
- For `Reasonless_Canceller::cancel()` use `Cancel_Refused( $message, 422 )` for a confirmed marketplace refusal and 502 or a throwable for uncertainty. The shared receipt holds accepted and ambiguous writes until the canonical refresh shows a terminal posting. An open snapshot cannot authorize another send. See [the adapter contract](../../../docs-internal/wiki/marketplace-admin.md#reasonless-cancellation-receipts-2397) and [the gotcha](../../../docs-internal/gotchas/reasonless-cancel-needs-confirmed-refusal-evidence.md) (#2397).
- A marketplace whose label depends on something of one order (Wildberries: no sticker until the customs declaration is filled) implements `Admin\Shared\Posting_Label_Refusal` (framework 2.1.36): `posting_label_refusal( $order )` returns the sentence (null = no reason), and «Этикетка» of that order is off with it in «Заказы» and on the order screen, with no label request. Read stored data only — it is asked for every row (`woodev/marketplace/admin/shared/interface-posting-label-refusal.php`, #2149).
- `Capability::GET_LABEL` and a `Label_Provider` also offer bulk «Этикетки» on «Заказы» (framework 2.1.50, #2273): the provider receives all eligible keys of one account together, including mixed delivery schemes, up to `max_keys()`. Return one file or `Label_Answer::files()` for the service to bundle; do not add a plugin bulk action. A stored document can cover several orders: row downloads reuse it, while a bulk download reuses only the exact selected set. Exclude preparing orders before looking up that document, and recheck every remaining order before a new request. Use `Site_Orders_Labels::covering( $account_id, $keys, true )` for the lookup, not the bounded row-state batch (gotcha `an-exact-label-set-can-hide-behind-newer-single-labels`).
- A marketplace whose article comes from elsewhere (Wildberries: the profile) implements `Admin\Product\Read_Only_Article` (framework 2.1.34): `read_only_article_text()` returns the sentence that says why, and the product tab then shows the article as a plain line with that sentence and no «изменить» (`''` keeps it editable; #2134).
- A mapping's «Атрибут товара» is picked by the attribute's name (a select of the shop's global attributes; the stored value stays the code, `pa_color`); nothing to adopt. A saved key that is not in the list stays as a typed name (framework 2.1.34, #2135).
- A marketplace adapter that has something to say about a product the import linked implements `Flows\Import_Product_Notes` (framework 2.1.34): `import_product_notes( $account, $content, $product )` returns plain sentences, which join the card's import note in «Карточки на маркетплейсе»; to show it at the product too, store the same fact for your `Link_Notes` there (#2136). Read the product and the card only — no request.
- A marketplace plugin keeps its own options in the `woodev_{plugin id}_` family and passes every table of its own to `Uninstaller::run()` as `$extra_tables`: uninstall drops the schema's tables, those recorded in `woodev_{plugin id}_schema_tables` (framework 2.1.39, for a table a newer copy created) plus the family, the account defaults and the framework's product meta — nothing else ([lifecycle.md](lifecycle.md#what-a-marketplace-uninstall-removes); `woodev/marketplace/data/class-uninstaller.php`, #2047).
- Read [traps.md](traps.md) once per plugin — it is one line per trap and each links its gotcha.
