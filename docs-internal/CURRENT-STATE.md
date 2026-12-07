# Current State — Woodev Plugin Framework

> **State only — never history.** Phase status, open debt, next actions, rig/infrastructure facts.
> Session history → `SESSION-LOG.md` (index, s50+) + `sessions/sNN.md` (per-session detail).
> Lessons learned → a gotcha (`gotchas/{slug}.md`) if it is about code or a mechanism, the session
> file if it is about how the work went. **Never a third copy here.**
> Program map → `specs/2026-06-25-shipping-module-decisions.md`.
> This file is the shared truth of the direct and the bot mode (`wiki/bot-mode.md`).

**As of 2026-12-07 (release 2.1.49, MacBook):** **bot mode runs beside the direct mode** — bot:Framework (this repo, docs-internal, process docs) and bot:Plugins (all plugins, EDD) on the Mac, room «Woodev Dev Team»; see [bot mode](wiki/bot-mode.md). Framework **2.1.49** is the latest release (07.12.2026: marketplace «Сбросить состояние» keeps a created card linked — a row the marketplace created goes back to «Создан» with its article and ids, only «Снять связь» cuts a link (#2268 ← #2265); marketplace admin at 1024 px — tables fit, bulk-dialog fixes, variation names, readable busy rows, and the optional `Capability::NO_MIN_PRICE` / `Capability::NO_VAT_RATE` that hide «Минимальная цена, %» and «Ставка НДС» (#2269 ← #2266); a framework payment plugin no longer fatals on the pay page of a missing order (#2271 ← #2270); planned 2.1.50). Before it 2.1.48 (06.12.2026: marketplace «Товары сайта» — a card that already exists and is being updated no longer gets the false reason «карточка ещё не создана» on send price/stock; the reason says the card is being updated, Ozon Seller and Wildberries alike (#2263 ← #2262)). Before it 2.1.47 (06.12.2026: marketplace admin — a send waiting for its next try leaves its row usable (#2257 ← #2255); «Поставки» table, the add-to-supply dialog and mapping rows fixed (#2258 ← #2256)). Before it 2.1.46 (06.12.2026: marketplace admin — the scanned-code Tab/Enter hint shows on «Поставки» too (#2251 ← #2250); «Сбросить состояние» warns of a created card's stock, and on `Releases_Reset_Imports` marketplaces also retires its `sync_state` rows under the account claim (#2253 ← #2252)). Before it 2.1.45 (06.12.2026: marketplace admin — a waiting row of «Товары сайта» stays usable on the `Releases_Reset_Imports` opt-in, table columns hold at 1024, one-object dialogs draw no bulk counters, optional `help_collapsed` on `Seller_Action_Field` (#2244, part A of #2240)). Before it 2.1.44 (06.12.2026: checkout no longer offers payment on receipt for a framework delivery on a foreign-currency order, `Checkout\Foreign_Currency_Payments` (#2239 ← #2238); marketplace first sync on account save, orders analytics names, unlink warning with the optional `Admin\Shared\Detach_Warning` seam (#2243 ← #2241)). 2.1.43 was never released: #2243 cancelled its release run on `main`. Before it 2.1.42 (05.12.2026: an order placed in another currency is exported in the shop currency by the rate saved in it, `Order\Order_Currency` and the `woodev_shipping_order_currency_rate` filter; foreign cash on delivery is refused at export; value conversion only on the `FEATURE_SHOP_CURRENCY` opt-in (#2236 ← #2209)). Detail of 2.1.21–2.1.41 is in CHANGELOG.md (the Wildberries framework part WF1–WF12, WD1 is complete; marketplace schema revision 10; `order_source()`/`card_exporter()` deprecated, not removed). **Adapter-contract rule:** change a marketplace adapter contract only through NEW OPTIONAL interfaces — a new argument on an existing method fatals a released plugin (Ozon Seller 2.0.0 fataled when another plugin loaded a newer framework). **Upgrade note for plugins** (2.1.49, Wildberries): declare `Capability::NO_MIN_PRICE` and `Capability::NO_VAT_RATE` in `Wildberries_Adapter::supports()` to hide the minimum-price and VAT fields; everything else in 2.1.49 is automatic, Ozon Seller is unchanged. **Upgrade note for plugins** (2.1.48, 2.1.47, 2.1.46): none, all changes are automatic with the framework. **Upgrade note for plugins** (2.1.45, Wildberries): set `help_collapsed` on the «Честный знак» `Seller_Action_Field` and ship framework 2.1.45; Ozon Seller is unchanged. **Upgrade note for plugins** (2.1.44, foreign-currency checkout): none, automatic for a plugin that registers `Checkout_Handler`. **Upgrade note for plugins** (2.1.42, foreign-currency export): CDEK, Yandex and Russian Post each need a change to export prepaid foreign orders in the shop currency (list in PR #2236); a plugin unit test calling `export()` needs `get_option` stubbed. **Upgrade note for plugins** (Yandex, Russian Post, 2.1.20): a unit-test double of `WC_Shipping_Method` that reaches the parent `get_rate_cache_context()` needs `get_instance_option_key()`. T-Bank instalments **2.0.1** on EDD 1849 (vkredit#40, new T-Bank webhook range). range-shipping, order-tracking-number, vkredit live only on Homelab (`/home/maksim/Projects/wordpress/plugins/<repo>`). Ozon Seller 2.0.0 on EDD 9765 (s244). ⚠ GitHub Actions for PRIVATE repos blocked until 01.12: private-repo merge evidence = local-ci (one `-w` run per workflow) + critic. Rig: Ozon Seller `main` `4b346b6`, `woodev/` = 2.1.19; account 2 «Пилотный магазин» = the client's REAL shop on a read-only key — keep until the operator says, never write to Ozon for it. Detail: `sessions/s245.md`, `sessions/s244.md`.
**Open follow-ups (2.1.49):** #2164 (frozen: drop the Place Order guard once WooCommerce 11.4 is the minimum); #2075 (Yandex Delivery: pass the framework the carrier price with the insurance the shop pays). **Next:** yandex#170 (a 429 hides «Яндекс Маркет» on a live shop; framework half #1974 shipped in 2.1.20, plugin PR yandex#172 merged, card still open) → bot:Plugins; Ozon post-release tails ozon#144, ozon#145; #98 wizard after 2.0. ⚠ Unit suite at the 512 MB edge on PHP 7.4 → #1842. Support tails: edostavka#178 waits for the shop's log line; #1818 on the board.

**Earlier sessions:** `SESSION-LOG.md` (index) and `sessions/sNN.md` hold the per-session state of every earlier session.

✅ **Fixtures carry real download ids `9001`-`9005`** (#910), so `LicenseCommandEndpointTest` drives
the real signed-envelope route. The admin license REST route refuses an ambiguous id (#907) but
**NOT** an id without a store product — registration retains such an engine, deliberately; the
divergence is stated in `resolve_license()`'s docblock.

⚠ **Addressing a `meta_query` part by "has a `relation` key" cannot tell the `AND` wrapper from a single
unwrapped part** — gotcha `a-relation-key-does-not-tell-the-and-wrapper-from-a-single-meta-query-part`.

⚠ **Four ways a UI change passes every gate and is still wrong** — a GREP'd vendor rule, a green
build that committed no bundles, a row rebuilt after an action (legacy CPT only), a probe whose
selector matches nothing. One line each under the `[rig/*]` and `[build/*]` topic indexes.

✅ **Base minimum is complete; SP-11 (#1078) is closed.** The current queue is in
`next-session-prompt.md`; priorities live on the board. The «new» orders
scope and badge mean unexported ∩ `EXPORTABLE_STATUSES` (#1024). Codex model rules live in
`CLAUDE.md`; launch and durable report-file fallback live in
`wiki/orchestrating-agents-with-orca.md`.

✅ **CI first-try reliability is ENFORCED** (#871): `.githooks/pre-push` rebuilds the bundles and
runs the catalogue gates by exit code in ~22 s — a worker may not build bundles while
`lint:i18n-sources`/`lint:i18n` read msgids out of the built one. Cause: `sessions/s134.md`.

⚠ **Two integration runs at once share ONE test database**; the loser reports YOUR code failing —
forbid the suite in every brief (gotcha `two-concurrent-integration-runs-share-one-test-database`).

⚠ **The orders page's own contract facts live in [wiki/architecture.md](wiki/architecture.md)** —
where it is mounted, how it highlights its menu item, which `window.wc.*` handles it declares by hand
and why every filter is URL-driven. They are reference: true regardless of which card is open.

⚠ **Do NOT ask the operator to log into the rig — a Playwright probe logs in itself**
(`admin`/`password`). For numbers without a browser use `wp eval` in the container, but **only the
browser catches a client defect** (s128). ⛔ **And no screenshots for him** — UI acceptance is
«готово, смотри риг»; artifacts live in temp and are deleted (operator, 13.09.2026).
⚠ The rig runs **`WPLANG=en_US`** — English chrome is the LOCALE, not a defect.
⚠ The rig theme is **Storefront** (s147, his choice). **We do not restyle WP/WC defaults** — gotcha `short-select2-fields-on-storefront-are-woocommerce-s-not-ours`.

⛔ **The old migration pilot (#762, closed 05.09.2026) does not describe the CDEK v2 plugin.** CDEK v2 ships as
the `2.3.x` line — above the highest installed `2.2.5.5` (operator, 06.09.2026), so the update reaches every site;
spec `specs/2026-10-06-cdek-v2-plugin-design.md`.

⚠ **`test-cdek` is a client of the LIVE CDEK contour, not a dictionary** — a grep over it says nothing about which cities it knows (`sessions/s113.md`).

✅ **CI works and the repo is PUBLIC** (since 27.08.2026) — no quota consumed; the exhaustion symptom is gotcha `every-ci-job-failing-in-two-seconds-is-a-billing-block`.

**Test measurements:** framework unit **11431** (1 skipped, normal order) / jest **4559** (145 suites), measured
25.11.2026 (s245, in a worktree at `ff46bfb9`); integration **632** (25.11.2026, s244). The one unit skip is the
baseline since #1311 — the Yandex/CDEK contract tests run on committed fixtures (s183). Plugin, e2e and acceptance
figures are in the session files and the plugin repos.
Integration is CI/coordinator-owned. Re-measure before quoting these as current gate evidence.

⚠ **A `.ts` msgid fails `lint:i18n-sources`** — it extracts from the BUILT bundle (s129).

⚠ **Integration only runs INSIDE the container**; `composer test:integration` on the host dies with
`Class "WP_UnitTestCase" not found`, which reads like a bootstrap regression and is not one. The
command is in gotcha `wpenv-windows-gitbash-path-mangling`.

⚠ **`phpstan` locally needs `--memory-limit=4G`** — at 2G the parallel worker dies printing `Found 1 error` + "result is incomplete", which reads like a real failure. CI also requests 4G in `.github/workflows/ci.yml`. Gotcha `phpstan-windows-parallel-worker-segfault`.

⚠ **Check `extension_loaded('sodium')` before interpreting SKIPPED** — as measured in s138, 1 in every checkout since #1311 (the contract tests read the committed `tests/_fixtures/legacy-v1/`). Windows needs `-d extension=sodium`; Homebrew PHP already has it compiled in. Gotcha `the-skipped-count-is-dominated-by-whether-sodium-is-enabled`.

✅ **`npm run test:e2e` runs Playwright against the LIVE RIG `:8973`, outside CI (#723).** ⚠ Tests the WORKING TREE the rig serves, and does NOT replace his own pass.

✅ **Integration is the COORDINATOR's job and is not optional.** A worktree cannot run it, and the
reason is NOT «no wp-env»: phpunit starts there and dies resolving fixtures, because
`WOODEV_FRAMEWORK_DIR` points at the main checkout (measured s118). Run it on the branch **checked
out in the main tree, inside the `tests-cli` container** — exact command in the gotcha named above.
jest runs from bash, never `npx jest`; `jest-unit.config.js` scopes `roots`, so a bare
`npm run test:js` is correct on its own (#188).

⚠ **A gate number copied from a handoff is an INFERENCE — re-measure** (s93, s100, s120); and a green
unit suite is not sufficient where our code meets someone else's contract (gotcha
`a-mocked-provider-proves-the-mock-not-the-contract`).

**The settlement search is scoped by the region even when it came from the DEFAULT** (#551/#552) — a
region whose `key()` is not in the settlement's own `ancestors()` is refused. ⚠ **Ask
`Location_Record::is_within()`, never `ancestors()` raw** — it is reflexive, and a settlement that IS
its own region publishes NO ancestors (#707, gotcha `dadata-collapses-region-and-settlement-into-one-key`).

**Open issues — 81 in this repo, measured 25.11.2026 (s245, including #1980).** The board split (Бэклог / Инбокс) is on the board, not here.
⚠ Count with
`gh issue list --repo kalbac/woodev-plugin-framework --state open --limit 500 --json number` and `project item-list --limit 1000` — s127's 53 was an undercount from
exactly that trap, and a naive reader reports a milestone-carrying card as empty. **PRIORITY LIVES ON
THE BOARD, not in this file** (operator, 04.09.2026, #644 part 3); its field and option ids are in
`AGENTS.md` → Backlog rule, and every open card carries one.
**`V2 готов` = two carrier plugins on v2, tested and compatible** (operator, 08.10.2026, #1179) — met; #567, #247, #285 done and 2.0.2 released in s182. **Read the board, never a card list retyped here** — a
retyped list is what went stale and got #644 filed.

**`location.levels` is a per-country matrix** (`levels[country][level]`) and the client reads it that
way; `location.countries` stays a flat chain-wide union, never naively combined with it (#289).

**#621 is held behind #639**, and its cheap fix is disproven: `get_order()` must preserve the
caller's concrete order class or a `WC_Subscription` becomes a plain order (`sessions/s103.md`).

**i18n rules live in `AGENTS.md` → Conventions.** Classify strings by their render path,
not their directory (`classify-an-i18n-string-by-its-render-path-not-its-file-path`). Russian
plural msgids need all three `msgstr` forms; in JS `_n()` cannot be fixed at all — do not rely on it
(`russian-source-i18n-plural-n`). Enforcement is partial: `lint:i18n` checks untranslated
English entries outside `scripts/i18n-allowlist.json`; `lint:mo` checks compiled freshness;
`lint:i18n-sources` requires extracted msgids in both `.pot` and `.po` (one-way, wp-cli 2.12.0).
Build `.mo` with `wp i18n make-mo` in the rig container; `update-po` can drop the obsolete
`#~` tail. Details: `the-mo-is-reproducible-from-the-po`,
`a-po-merge-that-drops-obsolete-entries-still-looks-well-formed`,
`lint-i18n-answers-about-the-catalogue-not-the-code`. JS bundles read handle-named JSON,
not `.mo` (`lint:js-i18n`, #1032; `js-translations-are-handle-named-json-files`).

**#567 visual translation review: DONE (s182)** — framework catalogue fresh (all four i18n gates green); the operator's ru_RU pass found only the Yandex plugin's missing catalogue (fixed, yandex#104). Every plugin needs a storefront `languages/*.po/.mo` + a catalogue-coverage test (skill `woodev-plugin-core` → services.md).

**Shipping method features support both declarations:** `$this->supports` before
`parent::__construct()` and `add_support()` afterwards. See
`a-base-constructor-that-assigns-what-the-subclass-just-set`.

**`Shipping_Plugin::includes()` is authoritative — [ADR-012](adr/012-shipping-includes-stays-authoritative.md).**
Add new shipping classes there, or `ClassMapCompletenessTest` fails. The reverse guard is the **only** gate on
"in the map but never required": integration stays green on it, because the autoloader resolves the class from `class-map.php`.

**A foreign exception's raw text is decided by WHO READS IT** (#608/#610): merchant or plugin
author → kept; customer → redacted; every LOG sink redacts unconditionally (#594). RESPONSE and NOTE
boundaries only; per-site table on the cards + `sessions/s101.md`.

**The checkout layer reports a builder conflict**; a failed lookup may throw. A location field's `takeover_condition` is
dropped and reported (#474, s113). An architectural card is decided by measurement, not by asking.

**The phpcs warning level is ARMED (#139)** — locally and in CI since #1235 (s176); `[]`-only too. **Line length is the one
deliberate hole and needs its own ruleset** —
`vendor/bin/phpcs --standard=phpcs-line-length.xml --report=summary ./woodev`; why it cannot be revived from the CLI: gotcha
`a-phpcs-rule-silenced-by-exclude-pattern-cannot-be-revived-from-the-cli`.

⚠ **`CLAUDE.md` (12 KB cap), `next-session-prompt.md` (16 KB cap) and this file (28 KB cap) run near their `lint:docs` gates** (`scripts/lint-docs.mjs`) — any addition must displace something.

**The checkout invariants that survive their cards** — #708: `validate()` enforces a takeover
field's `required` only when its condition owns the field AND WooCommerce rendered it. #707: ask
`Location_Record::is_within()`, never `ancestors()` raw. #709: `is_pickup_shipping()` is the single
source for the other three declarations, resolved LAZILY. **And the one that keeps costing
sessions: the «required» rule is implemented TWICE** — server `validate()` and the browser's
`refreshGate()` — so fixing one leaves the other (gotcha
`the-checkout-required-rule-has-two-halves-and-fixing-one-leaves-the-other`). #725 touched only the
browser half, deliberately and with a comment saying so.

**The «Place order» block is OPTIONAL** (#725, s112): checkbox «Блокировать оформление заказа»,
default ON; off makes `refreshGate()` **leave the button alone**, not force-enable it. ⚠ WooCommerce
NEVER disables that button itself. Settings section «Форма заказа», slug `checkout`.

**A checkout renderer's `detach()` unbinds and cancels NOTHING** (#573, s120) — the cascade counts
PICKS and asks `release.isStale()`; the busy token is the WRONG key for that question. Full detail:
gotcha `a-detach-that-only-unbinds-still-writes-through-whatever-was-in-flight`.

⚠ The export button is «Экспорт» (operator, 13.09.2026, #890). Action/menu declarations live in
[wiki/architecture.md](wiki/architecture.md).

✅ **The rig has two carrier fixtures (deactivated on the rig since s217 — activate them for framework e2e, `wiki/local-rig.md`); the order count is mutable.** Aggregate tests need
at least two carriers: one source exercises a different shape. Seeders add new rows; they
do not backfill existing ones (#868), so a new column needs representative rows carrying it.

**Operator decisions still shaping the work:**

- Legacy CPT storage remains supported (#839): «ещё много сайтов сидят на нём».
  HPOS-only was rejected; order operations must work with both stores.

- At most one carrier marker per order remains the declared invariant (#924). The code
  does NOT enforce it — it only reports violations through `_doing_it_wrong()` under `WP_DEBUG` (#932).
  Operator (26.09.2026, YAGNI): «на практике нет; для этого нужна реализация мультидоставки, которой у нас нет».
  Details: gotcha `the-orders-filter-stands-on-two-unenforced-carrier-invariants`.

- The handshake secret remains in the redirect URL (#382): one use, 15-minute lifetime,
  bound to `state` + `user_id`; the long-lived `access_token_secret` travels by POST.
  PKCE was rejected.

- Default plugin settings live on `Woodev → Настройки`; WooCommerce «Интеграции» is allowed in exceptional
  cases, none yet (#777; 25.11.2026). Marketplace plugins and payment gateways differ (`AGENT-RULES.md` Rule 8).

- *We offer narrowing, we never force it; the merchant's only switch is the region field itself*
  (#437).

**FIRST vendored runtime JS in the framework: IMask, pinned, for the checkout phone mask.** Its
country table is GENERATED (`npm run generate:phone-masks`, `lint:phone-masks` fails when stale);
libphonenumber is a devDependency and must never be enqueued; adding a country is one ISO code, never
a typed template. **[ADR-011](adr/011-vendored-imask-and-generated-phone-masks.md)** + gotcha
`a-hand-typed-format-table-drifts-from-the-real-spec`.

**No jargon in merchant-facing copy** — rule in `AGENTS.md`. **TS is scoped to `src/` only** (#542),
never the raw-served frontend.

**#528 «Города вне списка»** — default OFF, only for «Список с поиском»; ON → select2 `tags`, OFF →
Card #517's abandon mechanism gated off.

**`select2:close` fires BEFORE `select2:select`** — any guard shaped as "the pick will cancel the
close" cannot work. Gotcha `select2-close-fires-before-select2-select`.

## Contracts, traps and tooling — pointers only

**The checkout location layer's contract facts moved to
[wiki/architecture.md](wiki/architecture.md) in s119 (#778)** — `resolve_key()`'s `null`,
`compose(...parse())` not being the identity, `set_label()` on native fields, the ownership guard,
and the «required» rule's two halves. They are reference: true regardless of which card is open.

**The #474 ownership invariant is enforced:** a location field’s `takeover_condition` is
dropped and reported. Current open work lives on the board.

**Rule 7 (which checkout column the cascade attaches to) has three parts and lives in
`AGENT-RULES.md`**, 7c settled 24.08.2026 (#475), with five `file:line` citations in the rule
itself. Do not summarise it here; 7b was re-litigated once already because it lived only in a
session file.

**⚠ Compare SKIPPED, not assertions** — with sodium enabled, the baseline is
**1** everywhere since #1311 (it was 6 without `plugins-reference/` at s138); re-measure before using it as a current count (gotchas `a-worktree-silently-skips-five-contract-tests`,
`the-skipped-count-is-dominated-by-whether-sodium-is-enabled`; the old "66" was never a contract).
Every other trap — worktrees, jest/PowerShell, Codex under Orca, stacked-PR merges, integration
flakiness, the three field modes and their Russian labels — is one line under the `[tooling/*]`,
`[testing/*]` and `[rig/*]` topic indexes, mapped from `GOTCHAS.md`.

⚠ Before probing `test-cdek` credentials, read gotcha
`the-cdek-fixture-credentials-are-not-the-option-they-look-like` — the obvious option is a decoy.

**`@since` ceiling:** `composer.json` → `extra.woodev.planned-release` is the authority and `SinceTagCeilingTest` enforces it; the current values live in `AGENTS.md` (Conventions table, `@since` row). See `AGENT-RULES.md` Rule 5 (semver, and inherited code → `1.0.0`).

**Agents and Orca — the recipes, the caps and the launch traps are
[wiki/orchestrating-agents-with-orca.md](wiki/orchestrating-agents-with-orca.md).** The two facts
worth carrying without opening it: a fresh worktree needs **no install step** but its `vendor` must
be COPIED and never shared; stage files by name, **never `git add -A`** there (the CRLF-dirty start
ended in s135), and remove the worktree through Orca.

**Building a rate? Read the two `[woocommerce/shipping]` gotchas from s117 first** — `add_rate()`
silently ignores `description`/`delivery_time`, and stringifying a numeric cost lets
`wc_format_decimal()` turn `1.0e20` into `1.02`.

Gotchas: count in the `GOTCHAS.md` header.

## Program status (high level)

| Stage | Status | Notes |
|---|---|---|
| S0 Platform Split | ✅ DONE | the `platform-v2-*` git tags no longer exist (see ADR-005); base platform-neutral, resolver minimal, clean-break Phase 3 shims deleted |
| S1 Shipping | ✅ DONE | PR #20; PSR-4 module; rate/packing seam + conformance audit |
| S2 Box-packer | ✅ DONE | PR #21/#22; woven into rate-calc single-seam template |
| S3 Licensing | ✅ DONE | need-license (PR #25) → React UI (PR #31) → webhooks + Ed25519 signing (PR #35) |
| Remote-deactivation UX | ✅ DONE | command cycle proven live (push prod + pull rig); B-13/14/15 resolved |
| Checkout field layer (§8) | ✅ DONE | PR #132 → `957c039` |
| Shipping SP-track | ✅ DONE | SP-1…SP-11 complete; the carrier plugins are released on v2. Map = `specs/2026-06-25-shipping-module-decisions.md` |
| Marketplace module | ✅ SHIPPED | `woodev/marketplace/` since 2.0.29, completed over 2.1.x; first consumer Ozon Seller 2.0.0 (25.11.2026). ADR-013, `wiki/marketplace-admin.md` |
| Location provider layer | ✅ DONE | 16/16 tasks; record-level defects closed: #334, #330, #336, #328, and in s78 #352 (mixed-provider chain), #350 (settlement typed without picking), #346 + #333 (stale record reads as absent) |
| S5 React admin | ✅ DONE | React settings, wizard, licenses, plugins and shipping orders shipped |
| S4 EDD / S6 ecosystem | ⚪ deferred | post-v2.0 |

## Phase Status (subsystems)

**The per-subsystem matrix is [wiki/architecture.md](wiki/architecture.md).** Browser verification
there is historical evidence, not a fresh acceptance run. The live programme stage is the table above.

## Known Bugs / Open debt

- [⚠️] `class-payment-gateway.php` ~3.6k lines — trait-extraction candidate (#117).
- **s184 open debt:** >1000 variations are silently truncated by the wizard (cap 20×50, rated near-zero, not carded). (#1332, the
  #1279 upstream issue and the rig orders were all closed on 16.10.2026.)
- **B-2 loader-protocol forward-tolerance:** the resolver loads framework classes from the **highest registered copy for the whole fleet**; `backwards_compatible` deactivates-with-notice any plugin below that copy's min. Rules → `AGENT-RULES.md` Rule 3.

### Public docs

**Merchant docs on woodev.ru (Russian, BetterDocs) — separate from this developer site:** plan and decisions on #1342.

✅ **Published (s183):** Astro Starlight site in `website/` → <https://kalbac.github.io/woodev-plugin-framework/> (GitHub
Pages, source Actions; `docs.yml` builds every PR touching `website/**` and deploys on `main`). Written
against 2.0.x and critic-checked; the framework version is read from `Woodev_Plugin::VERSION` at build time. Rules:
`DOCS-SCHEMA.md` → "Public docs". Code/docblock discrepancies found while writing: #1316 (closed).

## Next Actions

**Next:** use `next-session-prompt.md` for the current handoff and GitHub Project №6 for open work and priorities.

**Issue lists and priorities live on the board.** `FUTURE-BACKLOG.md` is frozen.

## 🔔 Cross-Project Reminder — Ecosystem Orchestration (dormant)

- **Trigger:** v2.0.0 shipped AND stable in production for several weeks. When it fires, surface it in the session-opening summary; do **NOT** auto-start; point the operator to the spec and read its "Prompt for the Future Agent" section first.
- **Spec:** `D:\Projects\woodev_theme\docs\superpowers\specs\2026-05-13-woodev-ecosystem-orchestration-spec.md`.

## Local rig

**How to operate it — the carrier table, the standard option values, the two environments, the
shell recipes and the timings — is [wiki/local-rig.md](wiki/local-rig.md) → "Operating the rig".**
This section retains mutable state and the operating warnings.

- **Last recorded stack:** WordPress 7.1 + WooCommerce 11.2.1 (HPOS on), WC measured 03.11.2026 (s212; 11.1.0 on 05.09.2026), dev `:8973` / tests `:8974`. Measure the served stack before relying on these versions.
- **Two machines:** Windows desktop + macOS laptop; inspect container state before use.
  Operating recipes: [wiki/two-machine-setup.md](wiki/two-machine-setup.md).
- ⛔ **Never `docker volume prune` / `docker system prune --volumes` on this machine.** The
  operator's `wordpress-test` stack holds ALL real plugins in one env and its volume sits unattached
  while the stack is `Exited` — a prune wipes it. Inventory: [wiki/local-rig.md](wiki/local-rig.md).
- ⛔ **Issuer `:8090` — KEPT, do NOT touch.** The operator uses it independently.
- ⚠ **The rig serves the WORKING TREE.** Name the branch out loud, switch the tree BEFORE asking
  anyone to look, and leave it there until the pass is over — s92 switched back «for tidiness» and
  cost the operator a whole pass. Confirm by measurement, not by intention:
  `grep -c "<a symbol the fix introduces>" <the served file>`. Gotcha
  `rig-serves-the-working-tree-branch-switch-reverts-fixes`.
- ⚠ **The classic picker probe uses `/classic-checkout/`.** `/checkout/` is the block checkout:
  SP-11 is implemented, but classic `form.checkout` selectors do not apply there. Cart: `?add-to-cart=12`. Gotcha
  `rig-checkout-url-is-the-block-checkout`.
- Going to the rig for the pickup layer? The order matters or the button is simply absent:
  [wiki/rig-pickup-walkthrough.md](wiki/rig-pickup-walkthrough.md).

## Infrastructure Reference

- **Version:** `Woodev_Plugin::VERSION` (in `woodev/class-plugin.php`) — the current value is in `woodev/class-plugin.php` (a release gets the matching `vX.Y.Z` tag). **Raising VERSION on `main` publishes a release** — do it deliberately (#285).
- **PHP target:** 7.4–8.x (Composer dev platform 8.1) · **WP min:** 6.6 · **WC min:** 7.0
- **Tests:** Brain Monkey (unit) + WP Test Library (integration). `composer check` = phpcs + phpstan L3 + unit. JS tests must run **from bash**, not PowerShell (gotcha `powershell-drops-the-roots-flag-from-the-jest-command`).
- **CI:** GitHub Actions. **Merge PRs:** `gh pr merge <N> --squash --delete-branch` only after every job is confirmed green with state CLEAN; never `gh pr merge --auto`.
