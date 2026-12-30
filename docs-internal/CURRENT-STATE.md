# Current State — Woodev Plugin Framework

> **State only.** Phase status, open debt, next actions and rig/infrastructure facts.
> History: `SESSION-LOG.md` (s50+) and `sessions/sNN.md`. Code and mechanism lessons go in
> `gotchas/{slug}.md`. Lessons about the work go in its session file.
> Program map: `specs/2026-06-25-shipping-module-decisions.md`.
> Shared by direct and bot modes (`wiki/bot-mode.md`).

[2.1.60](../CHANGELOG.md#2160--2026-12-16) (#2350) opt-in XML GET tracking (#2346).

[2.1.61](../CHANGELOG.md#2161--2026-12-16) (#2355) mass-removal holds (#2352) and versioned single-order imports (#2349).
`postings.snapshot_version` nullable. Avito order opt-in awaits M13 timestamp check.

[2.1.62](../CHANGELOG.md#2162--2026-12-16) (#2358, item 220) AF3 (#2351) opt-in Autoload page. Schema 13/5.

[2.1.63](../CHANGELOG.md#2163--2026-12-16) (#2362, item 223).
AP7 (#2356) verified-report price reconciliation. Schema 14/5 (common/optional feed).
Listings Seller opt-in awaits M4/M11 correlation.

[2.1.64](../CHANGELOG.md#2164--2026-12-17) (#2364, item 224).
AF3 file address layout (#2361, #2360).

[2.1.65](../CHANGELOG.md#2165--2026-12-21) (#2373, item 232) fixes opening settings tabs with zero sections
(#2372, #2371). Schema 14/5 (common/optional feed).

[2.1.66](../CHANGELOG.md#2166--2026-12-24) (#2379, item 233) ships opt-in local XML publication
(#2377, #2378). Schema 15/5 (common/optional feed).

[2.1.67](../CHANGELOG.md#2167--2026-12-24) (#2384, item 234). Schema 15/6.

- [Local feed withdrawal](wiki/marketplace-admin.md#local-publication-without-marketplace-jobs-2377)
  (#2381, #2382) retires permanently deleted products and variations in the link transaction.
  Only proven draft-only withdrawals can be compacted. Previously available and unknown rows use
  adapter closure. Failed rebuilds serve the previous complete XML. The mass-removal hold applies.
- [First admission](wiki/marketplace-admin.md#first-admission-to-a-local-feed-2380) (#2380, #2383)
  lets local-feed adapters opt in to an account-level check before the first export. The adapter owns
  tariff acknowledgement. Auto-add remains a separate merchant choice. Existing offers retain their
  maintenance, refresh and withdrawal paths.
- Avito closure and reactivation evidence remain [M6 work](specs/2026-11-30-avito-plugin-design.md).
  Licensed-rig acceptance remains pending for the downstream adapter integration.

[2.1.68](../CHANGELOG.md#2168--2026-12-24) (#2387, item 237). Schema 15/6.
Admin order rates and pickup-point persistence use submitted locality (#2385, #2386).
Omitted locality is absent. Order locality is saved or cleared before fetching the pickup snapshot.

[2.1.69](../CHANGELOG.md#2169--2026-12-24) (#2390, item 239). Schema 15/7.
Avito AP5/M6 (#2388, #2389) requires exact identifiers and the published closure version.
Feed schema 7 records proof and preserves retention. `feed_published_closure()` exposes proof for
the exact account and article. [Tag and ZIP](https://github.com/kalbac/woodev-plugin-framework/releases/tag/v2.1.69)
verified after auto-publication. Listings Seller needs report correlation and live M6 acceptance.
See [adapter contract](wiki/marketplace-admin.md#confirming-a-published-closure-2388).

[2.1.70](../CHANGELOG.md#2170--2026-12-25) (#2395, item 242). Schema 15/7.
Confirmed deactivation immediately clears the local signed claim, pauses automatic checks until
successful activation and leaves the saved key editable for reactivation or replacement (#2392, #2394).
[Tag and ZIP](https://github.com/kalbac/woodev-plugin-framework/releases/tag/v2.1.70) verified after auto-publication.

**Latest public release: [2.1.71](../CHANGELOG.md#2171--2026-12-27)** (#2401, items 245 and 247). Schema 15/7.
[Stable tag](https://github.com/kalbac/woodev-plugin-framework/releases/tag/v2.1.71) at
`f990e1816f3e9cce13bf04ac7cd4376b924fd1f9` and
[ZIP](https://github.com/kalbac/woodev-plugin-framework/releases/download/v2.1.71/woodev-plugin-framework-2.1.71.zip)
verified after [main CI 52176681028](https://github.com/kalbac/woodev-plugin-framework/actions/runs/52176681028).
Asset 954688934, 5,202,252 bytes, SHA-256 `6fc47bb12f9c10c5f8d1e052bb100eca4f9e0c9d9a906d8ab2fb2f0a9f7e00ed`.
AP12 (#2397, #2398) holds unconfirmed reasonless cancellations. Enablement needs M14 evidence and
[refusal classification](wiki/marketplace-admin.md#reasonless-cancellation-receipts-2397).
AP2/AP3 (#2399, #2400) validates opt-in catalog lists on save and export admission. Avito opt-in pending.

**2.1.72 pending publication.** Schema 15/7.
#2409 adds optional initial stock and price sync flags. AF11 (#2410) adds optional listing wording and warehouse-free UI.
Next planned release is 2.1.73.

The first-click checkout guard (#2164) remains until WooCommerce 11.4 is the minimum.
The [shipping skill](../.ai/skills/woodev-shipping-plugin/references/method-features.md) covers delivery-on-receipt opt-in.

**Marketplace adapter contract:** extend released adapters through new optional interfaces. The
highest framework copy can load alongside an older installed plugin, so changing a required method
signature can break the plugin at load time.

✅ **Fixtures carry real download ids `9001`-`9005`** (#910), so `LicenseCommandEndpointTest` drives
the real signed-envelope route. The admin license REST route refuses an ambiguous id (#907) but
**NOT** an id without a store product — registration retains such an engine, deliberately; the
divergence is stated in `resolve_license()`'s docblock.

⚠ **Addressing a `meta_query` part by "has a `relation` key" cannot tell the `AND` wrapper from a single
unwrapped part** — gotcha `a-relation-key-does-not-tell-the-and-wrapper-from-a-single-meta-query-part`.

⚠ **Four ways a UI change passes every gate and is still wrong** — a GREP'd vendor rule, a green
build that committed no bundles, a row rebuilt after an action (legacy CPT only), a probe whose
selector matches nothing. One line each under the `[rig/*]` and `[build/*]` topic indexes.

✅ **Base minimum is complete; SP-11 (#1078) is closed.** Queue: `next-session-prompt.md`. Priorities: board.
The «new» orders scope and badge mean unexported ∩ `EXPORTABLE_STATUSES` (#1024).

**Agent dispatch.** Follow the shared machine agent rules (`~/.agents/AGENTS.md` on the Mac),
[quota checks](wiki/sizing-agent-waves.md) and [launch recipes](wiki/orchestrating-agents-with-orca.md).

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
| Marketplace module | ✅ SHIPPED | `woodev/marketplace/` since 2.0.29. First consumer Ozon Seller 2.0.0 (25.11.2026). ADR-013, `wiki/marketplace-admin.md`. Optional catalogue files (#2093, #2094, #2095), account-level auto-add and category exclusions (#2096). |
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

- **Wildberries #68:** Hand off `Initial_Link_Sync_Flags` after verifying the 2.1.72 tag and ZIP.
- **Avito AP4 (#2380):** Avito will adopt [first feed admission](wiki/marketplace-admin.md#first-admission-to-a-local-feed-2380) once released.

**Next:** use `next-session-prompt.md` for the current handoff and GitHub Project №6 for open work and priorities.

**Issue lists and priorities live on the board.** `FUTURE-BACKLOG.md` is frozen.

The adapter contract for independent local catalogue publishing is documented under
[local publication](wiki/marketplace-admin.md#local-publication-without-marketplace-jobs-2377).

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
