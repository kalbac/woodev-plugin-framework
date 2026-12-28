# Avito ↔ WooCommerce 1.0 Plugin Design (working name «Listings Seller»)

**Date:** 2026-11-30  
**Status:** draft — includes the owner's 30.11.2026 decisions (§22), the S0 measurements (§3), and the offline candidate reassessment (§21). Post-measurement 1.0 scope confirmation, unmeasured limits and deadlines, and final card estimates remain open.

**Target:** the first release, **1.0.0**, of a NEW plugin for WooCommerce shops that sell goods on Avito, built on the
framework module `woodev/marketplace/` the way Ozon Seller 2.0.0 and Wildberries Seller 1.0 are. Card
[#1986](https://github.com/kalbac/woodev-plugin-framework/issues/1986).  
**Evidence:** the fact base is [the research folder](../research/2026-11-26-avito/README.md): **D** =
[decisions.md](../research/2026-11-26-avito/decisions.md) (final), **API** =
[the API map](../research/2026-11-26-avito/api-map.md) (its §§ and conflicts C1–C8), **G n** = row n of
[the gap map](../research/2026-11-26-avito/gap-map.md) as re-read in
[spec-input.md](../research/2026-11-26-avito/spec-input.md), **P n** = requirement n of the design partner
(§14, from #1986). The [Sonnet draft](../research/2026-11-26-avito/spec-draft.md) was used as input and is superseded by this file.
Labels: **SOURCED** (Avito's OpenAPI text or an official page, through the API map), **MEASURED** (the read-only probe
of 28.11.2026 and the owner-profile trials of 11–15.12.2026, [measurement.md](../research/2026-11-26-avito/measurement.md)), **READ** (framework code read for this
spec at `9a739379`, release 2.1.29, through Serena on this worktree), **M n** (to be measured, §3.3), **I n**
(interpretation: a gap this spec closed, §20.2), **T n** (tension, §20.3), **Q n** (a question only the owner can
answer, §22). No request was sent to Avito for this spec.

## 0. How to read this spec

§1 binding decisions. §2 product boundary, identity and what each part needs from the seller. §3 phase 0: what the
probe of 28.11 showed and what is still to measure. §4 capability → seam map against 2.1.29. §5 publication by feed —
the central new part. §6 parts switched off by access. §7 listing content. §8 stock, §9 prices, §10 load report, §11
existing listings, §12 autoload profile and money, §13 orders. §14 the design partner's fourteen requirements. §15
framework extensions, §16 plugin parts, §17 admin pages, §18 data model, §19 errors, limits, tests. §20 registers
(unverified facts, interpretations, tensions, residual risks). §21 implementation card list. §22 «Вопросы владельцу» and his answers.

**Five facts the reader must know.**

1. **The feed creates goods listings and supplies their content** (API §3–4, scheduled creation measured in §3.3).
   The API also supports direct price changes (§9). Archiving by omission is sourced and remains to be measured (M6).
2. **Access is paid and split by part** (API §1.2), and **no API tells a goods seller's tariff or subscription**. A
   token was issued to a profile whose tariff and subscription state the probe could not read, and the same token was
   refused **per method**, mostly without a cause (MEASURED).
3. **The same key can spend the seller's money** — paid placement, promotion, a load that ignores the schedule's
   publication limits (API §1.3, §3.1, §3.2).
4. **No public seller sandbox was found** (API §8). Measurement and acceptance use real cabinets.
5. **The Wildberries framework work is released** (2.1.29: WF1–WF12 and WD1). Results without a task number, seller
   actions with input, cancel without reasons, unit actions, several-file labels, seller-delivered orders and the
   carrier bridge exist. §15 lists only what is genuinely new.

## 1. Binding decisions

Source: [decisions.md](../research/2026-11-26-avito/decisions.md) (owner, 27.11.2026). Where any research file
disagrees, that file wins. This spec does not reopen a decision; where a decision cannot be kept to the letter, or the
design partner's input pulls against it, the place is a tension of §20.3 with a proposal and a question in §22. **The owner answered all thirteen questions on 30.11.2026, each by its
recommendation**; the answers are final like D1–D13 and are recorded in §22, §20.3 and
[decisions.md](../research/2026-11-26-avito/decisions.md).

| Id | Decision (short) | Where it lands |
|---|---|---|
| D1 | Feed + load report with the listing link + stocks + Avito Delivery orders + prices; a part the seller has no access to is switched off with a clear reason; no chats, promotion, reviews, statistics | §2, §6; T2, T6 |
| D2 | Name, slug, icon only after Avito support answers (terms 2.7); neutral working name | §2; T10 |
| D3 | Orders of Avito partners (pickup points, parcel lockers, the Yandex courier): list, confirm, cancel, labels (pickup points only), courier time. Own courier and self-pickup: visible, acted on in the cabinet. **Amended by the owner, 30.11.2026 (Q4):** orders of the seller's own delivery with a tracking number are in 1.0 | §13; T5 |
| D4 | Goods sections only; fields from Avito's directory; checked on 2–3 categories and said so | §7.1 |
| D5 | Existing listings linked (earlier feed `Id` = SKU automatically, else by hand); taken under management only with every required field; own feed link beside others; replacement of description and photos warned | §11 |
| D6 | Out of stock → stock 0, listing stays; product deleted or unpublished → archived, with a warning; an incomplete build serves the previous file | §5.4–5.6, §8; T1, T8 |
| D7 | Shop price by markup rules: by API at once and the same in the feed | §9; T11 |
| D8 | One address per account, replaced per category and per product; one product → one listing | §5.1, §7.2 |
| D9 | The plugin does not spend money: no paid services; placement only from a bought package; schedule set by the seller, or by the plugin with confirmation; «Загрузить сейчас» warns | §7.6, §12; T3, T4 |
| D10 | No chats | §2; T6 |
| D11 | ТН ВЭД, ОКПД 2 and document fields from product properties; «Честный знак» entered in the order | §7.2, §13.4 |
| D12 | Wildberries first; shared extensions designed for both; the measurement may be earlier | §4, §21 |
| D13 | **Owner, 30.11.2026 (Q12):** plan 1.0 around D1 plus §14 and the Q4 tracking-number flow; a test build after wave 1; release after wave 3. Final confirmation follows S0 | §3, §21 |
| R1–R6 | Non-domain logic in `woodev/marketplace/`; PHP-driven React; the «Заказы доставки» table mechanisms; adapter contracts change only by new optional interfaces; licence gate by default; merchant-visible conveniences ship now | every section |

Project rules that also bind: the admin trusts the merchant and no protection is invented without a real case (KISS);
merchant diagnostics only behind «Логирование»; technical knobs are constants and filters, not settings; merchant texts
never say «чекаут» or «фреймворк» and never name a framework version; delivery code is not touched; no secret, seller
data or buyer data in this public repository or its tracker.

**Input that arrived after the decisions** (#1986, 28.11.2026): the measurement, and the requirements of a design
partner — an active Avito seller (variable goods, two accounts, feeds built by his own scripts) who tests the plugin
for a free one-year licence. His three notable findings: order import is **not available to private-person accounts**;
several accounts are needed **only as a per-account `Id` prefix** for now; the discount-mailing API is unstable and
limited per second.

## 2. Product boundary and identity

**Working name: «Listings Seller».** The plugin identifiers below are **placeholders** until the name is decided (D2). They
are used during development and frozen — renamed everywhere if need be — **before the first release** (card AP10, I1).
The marketplace id sets the table prefix, so no site outside the project installs the plugin before the freeze.

| Item | Value | Note |
|---|---|---|
| Repository | [`kalbac/woocommerce-avito-seller`](https://github.com/kalbac/woocommerce-avito-seller), private | Existing repository renamed with owner approval |
| Version | `1.0.0` | |
| Marketplace id | `listings` | within `Schema::MAX_ID_LENGTH` 16 (READ `data/class-schema.php`); table prefix `woodev_listings_` |
| Plugin id, text domain, namespace | `listings_seller`, `woocommerce-listings-seller`, `Woodev\Listings_Seller` | Ozon Seller's shape |
| Menu | own top-level entry, own icon (full square, no rounded corners) | R2 |
| Base class | `Woodev\Framework\Marketplace\Marketplace_Plugin` | R1 |
| Supported | HPOS and legacy order storage; the PHP, WordPress and WooCommerce floors of Ozon Seller 2.0.0 | |
| Installed-site data | none of ours exists | every key this spec names becomes a contract at 1.0.0 ([ADR-005](../adr/005-platform-v2-clean-break-policy.md)) |
| Licence | the default gate (R5); what it does to the file: §5.8, T9 | |

The name of the marketplace reaches every screen from **one place**, the settings descriptor, so that the answer on
terms 2.7 changes one value (T10).

**Planned for 1.0 (D13).** Connection by the seller's own keys · goods categories and fields with their dependencies, mappings and
profiles · listing texts assembled by rules · the file and the autoload profile · load report at the product ·
existing listings: list, link, take under management, reconcile · stock · prices · Avito Delivery orders of partner
delivery, courier time, labels, «Честный знак» · orders of the seller's own delivery with a
tracking number (Q4) · several accounts as the module offers them · diagnostics, tools, the
shared analytics.

**Not in 1.0.** Chats (D10) · promotion, paid services, discount mailings, reviews, statistics (D1, D9; T4, T6) ·
cars, real estate, jobs, services (D4) · actions on orders of the seller's own courier and of self-pickup (D3) · accepting a returned courier parcel (`acceptReturnOrder`: accepted by
itself after two weeks — SOURCED, API §6.2) · importing a listing into a product: the API gives title, price, category
and address only (G 11) · one product in several cities (D8) · the `authorization_code` application flow: it has no
scope for stocks or orders (API §1.1).

**What each part needs from the seller.** SOURCED (API §1.2) unless marked.

| Part | Needs | Probe of 28.11 (one profile; its tariff and subscription state is unknown to the probe) |
|---|---|---|
| Keys, listing list, price by API, linking by hand | a tariff (keys exist only with one) | token and listing reads answer 200 |
| Publication by file, load report, the ids of an earlier feed (so linking by article) | + «Расширенная» or «Максимальная» subscription; in some categories also a verified business | profile 403, reports 401, no cause given |
| Stock | + that subscription, **company status**, autoload connected | not measured (the read is a POST) |
| Delivery orders, labels, marking | a **company or sole trader** with delivery for business, on any tariff | 403 with the cause in words |

**A private person** therefore gets, at most, the file, the report and prices — no stock and no orders (the partner
confirms the orders half). The product page, the settings help and the merchant docs say so before purchase; the
plugin says it per part (§6).

**What the merchant does in the cabinet** (settings help and merchant docs): confirm company data, pay the tariff and
the subscription, accept the autoload rules, enable delivery for business, create the keys
([access list](../research/2026-11-26-avito/access-needed.ru.md)).

## 3. Phase 0 — measure before the design is final

### 3.1 Done: the read-only probe (28.11.2026, PR #2080)

One owner profile, 23 `GET` requests and the token call, no write. What it settled:

| Finding (MEASURED) | Consequence | Where |
|---|---|---|
| A token was issued (24 h, no refresh) and accepted by the account and listing reads, while autoload and orders refused the same token. The profile's tariff and subscription state is unknown to the probe | «the key works» is `GET /core/v1/accounts/self` answering 200 — nothing more | §6, §16 |
| Autoload: profile **403** «Получение профиля недоступно.», reports **401** `Forbidden` — the same token answers 200 elsewhere | A 401 or 403 on one method is a **refusal of that part**, never «bad key»; the account is not paused on it | §6, §19.1 |
| Orders: **403** with the cause in Russian words; the `code` repeats the status | Show Avito's sentence; never branch on its wording | §6 |
| `GET /core/v1/items` hides `old` listings by default: 0 rows, yet 5 `old` exist | Every status is asked by name; an empty list is not evidence | §11 |
| `GET /tariff/info/1` → 404 for a goods seller | No tariff call is made | §6 |
| `X-RateLimit-*`: items 25/min, item info 500/min, orders 500/min, **autoload reads 10/min, refusals counted**; counters are per method group | Bucket table of §19.2 | §19.2 |
| The category tree is readable without the subscription | The category step works before the seller pays | §7.1 |

Not shown by it: any profile **with** access (so «403 means no subscription» is an inference, not a measured pair);
stock; any write; orders, labels, report shapes.

### 3.2 Rules every later measurement brief repeats, word for word

1. **Spend nothing on purpose:** no paid service, no promotion field, no single paid placement. Every write is listed
   in the measurement file **before** it is sent, with what it may cost and what it leaves behind; money spent is
   reported.
2. Existing listings the owner did not name are never changed, closed or adopted. Listings are closed, never
   «STOP»-ed.
3. An existing feed link and schedule are read, kept and restored; nothing of theirs is removed.
4. `autoload/v1/upload` only on the owner's word for that run: it publishes everything publishable.
5. An order only with the owner's separate permission, after support answered.
6. Keys are never printed; no token, header dump, option dump, seller name or buyer data goes into a transcript, a log
   or the measurement file. Listing ids, titles, addresses and phones are reduced to their shape.
7. On somebody else's cabinet (written consent) only read calls are made. No scoped key is documented, so this is
   discipline: the brief lists the allowed methods one by one.

### 3.3 Measured and open

**M0p** ([#2089](https://github.com/kalbac/woodev-plugin-framework/issues/2089)) is blocked. Framework item 53
records on 07.12.2026 that the partner declined to share access. A substitute profile needs its own written consent
and read-only brief under §3.2. **M0b** ([#2090](https://github.com/kalbac/woodev-plugin-framework/issues/2090))
has partial evidence from the owner's profile. **M0c** ([#2091](https://github.com/kalbac/woodev-plugin-framework/issues/2091))
is optional for S0 under [#2092](https://github.com/kalbac/woodev-plugin-framework/issues/2092). The available
records contain no Avito support permission for the real-order trial. Q13 requires affirmative support permission
for the proposed order on an own listing, followed by separate owner permission for that run (§3.2, §22).
The earlier order read returned 403. The approved 100 RUB total live test budget governs spending. Q13 and
the post-measurement D13 decision each require their own record.

- **Access (M1, M3).** With working keys and manual mode, profile and v4 history reads returned 403 and 401.
  Both returned 200 after the owner saved the sole empty static HTTPS feed. The sampled `Url` report showed
  `error` and current summary/items returned 404. The cause and receipt of the empty file remain unverified.
  This transition is evidence for one profile. The earlier, separate empty-file checker receipt supplies no
  diagnostic for the API error.
  [PR #2314](https://github.com/kalbac/woodev-plugin-framework/pull/2314)
- **Standalone format check (M4).** The v1 two-row headphones file produced three inferred vendor/model
  messages. After those values were made explicit, the exact
  [v2 fixture](../research/2026-11-26-avito/avito-m0b-manual-v2.xml) passed with only informational condition
  messages. This verifies the format of those rows. The checker excludes photo verification, and live manual
  import remains open. [PR #2317](https://github.com/kalbac/woodev-plugin-framework/pull/2317)
- **Scheduled import (M3–M4).** A scheduled `Url` run from the single static HTTPS fixture ingested both v2
  rows. The current report exposed the rows during overall `processing`, first without listing mappings and
  later as `active` with mappings agreeing in both directions. The report still showed `processing` after
  closure, and the last-successful summary still returned 404. The 10 min 03 s interval was from the fixture's
  modification to report start. Downloader timing and final report latency were unobserved.
  [PR #2318](https://github.com/kalbac/woodev-plugin-framework/pull/2318)
- **Price and stock (M10–M11).** With scheduling off, one active listing's direct price changed
  **1800 → 1801 → 1800 RUB**. Each successful write was confirmed by a separate listing read. An older
  scheduled file overwriting an API price and wider category support remain open. Strong-consistency stock reads
  for both active rows returned HTTP 200 with `{}`, as the expired-listing read had. There was no quantity or
  reservation baseline and no stock write. [PR #2318](https://github.com/kalbac/woodev-plugin-framework/pull/2318)
- **Tariff and cleanup (M5–M6).** The cabinet showed **1498/1500** included category placements remaining.
  Wallet history showed zero operations from **12:08:59 to 12:45:02 UTC**. Tariff-advance, per-view and later
  charges, final balance equality against the earlier raw balances, and recovery of the two placement slots
  remain unverified. The owner closed both listings individually. Both read back as `old` with mappings intact,
  active listings returned to zero, and the original empty XML was restored byte for byte. Scheduling read back
  disabled, with the sole test URL and schedule days and hours still present. Rate equality, URL removal and
  return to manual-only mode remain open. [PR #2318](https://github.com/kalbac/woodev-plugin-framework/pull/2318)

Later measurements add these sampled results:

- **Category fields (M2).** Owner credentials retrieved field dependency rules and inline `Delivery` lists for
  three sample categories. Refrigerator metadata identified `MultiName` as the shared variation group tag.
  Partner coverage and import behavior remain open. [Directory evidence](../research/2026-11-26-avito/m2-directory-evidence.md)
- **Dynamic URLs (M3).** The standalone checker retrieved PHP-served XML on extensionless, `.xml`, and
  query-string URLs. Scheduled ingestion was observed on static HTTPS. The production downloader still needs
  to fetch and ingest the exact shipped route. [Checker evidence](../research/2026-11-26-avito/public-checker-dynamic-url-evidence.md)
- **Settled reports (M4).** The historical readback recovered the same two settled rows through `current` and
  `last_successful`; five reports on one history page had distinct descending start times. Exact fetch-to-report
  and settlement latency, tie and missing-timestamp behavior, mapping batch size, and large report shape remain open.
  [Historical readback](../research/2026-11-26-avito/measurement.md#m4-historical-report-readback-20122026)
- **Scheduled price control (M11).** The independent listing read still showed the newer API price after two
  distinct scheduled reports settled. Two complete GETs of the older-price XML finished just after the respective
  report starts. Client attribution and exact XML-to-report correlation remain open, so automatic price
  reconciliation remains gated. The price and the trial's saved-profile baseline were restored. The test URL and
  schedule remained configured and disabled.
  [Price trial](../research/2026-11-26-avito/measurement.md#m11-scheduled-price-control-20122026)
- **Billing follow-up (M5).** The later screen showed two views totaling 3 RUB on the December 15 row and no
  visible December 20 trial charge at capture. Final invoiced cost and later adjustments remain open.
  [Billing evidence](../research/2026-11-26-avito/measurement.md#billing-screen-follow-up-21122026)

The table gives the full measurement scope. The observations above settle only the sampled cases. See the
[outcome register](../research/2026-11-26-avito/measurement.md#33-outcomes) for the remaining controls.

| # | Measure | Source | Settles |
|---|---|---|---|
| M1 | The same reads as the probe on a profile **with** access: the positive half of each refusal pair. The stock read `POST /stock-management/1/info` with and without access (a read by meaning, a POST by form — allowed by the owner as a read, Q13) | M0p, M0b | §6 — whether stock access is detectable at all |
| M2 | Fields of 2–3 chosen categories: value lists, `dependencies`; which sections D4's list maps to; which tag groups variations (`MultiItem`, a group identifier — P13); the `Delivery` option values | M0p (read) | §7, AF7 |
| M3 | Autoload profile: read; add a second link beside an existing one; is `agreement` demanded; meaning of `rate`. Does Avito download a URL served by PHP (query string, REST path, `.xml` ending); fetch times, user agent, compression | M0p (read), M0b | §5.7, §12 |
| M4 | A file of 2–3 ads: time from fetch to report, report v4 shapes, `avito_status` values, message codes, id lookup both ways and its batch size; a real report of a large catalogue (shape only) | M0p (read), M0b | §10 |
| M5 | Schedule against «upload now»; what a publication costs on the tariff; `ListingFee: Package` without a bought package (C2) | M0b | §12, T3 |
| M6 | Absence from the file → archive, and how fast; the same `Id` back → reactivation **and what it costs**; a past `DateEnd` closes one ad — also one that was removed from the file and activated again by hand (P14) | M0b | §5.4–5.5, §11.3, Q1 |
| M7 | The file link answers 404, 500 or times out — alone, and beside a second working feed: are our ads archived? (test ads only) | M0b | §5.8, T15 |
| M8 | The same `Id` in two feeds of one profile (an old generator still running) | M0b | §11 |
| M9 | Adopting a hand-published ad by `AvitoId`: which fields are replaced; what happens to paid options it had | M0b | §11, T3 |
| M10 | Stock write and read: reserved units, the «Несколько штук» switch, a listing not published by autoload, restore after an order | M0b | §8 |
| M11 | Price by API, then a load with an older price (C7); which categories accept the call | M0b | §9, T11 |
| M12 | Photo limits in the chosen categories; an unchanged URL is not downloaded again | M0b | §7.4 |
| M13 | Orders: statuses, `items[].id` against the file `Id`, `availableActions`, deadlines, `serviceType` values (C8), a line with count above 1 | M0p (read, if his accounts are not private), M0c | §13 |
| M14 | Courier order: shape of the time ranges; whether `cncSetDetails` is also required; markings before confirm | M0c | §13.3–13.4 |
| M15 | Labels: task, download before readiness, formats, ids per request (C3) | M0c | §13.5 |
| M16 | Limits of the token call and of the autoload **writes**. No 429 is provoked | M0b | §19.2 |
| M17 | An own-delivery (`dbs`) order: what `delivery` carries — the service, the pickup point's code and address text, the recipient — and whether that is enough to choose the same destination in our CDEK or Yandex plugin; whether Avito accepts the tracking number of a shipment the shop made itself | M0p (read, if his accounts are companies), M0c | §13.6, AP12 |

Record each result with fixtures in `measurement.md`. §20.4 carries any M0c cases left open under Q13.
The [S0 implementation gates](#s0-implementation-gates) describe where these results constrain individual cards.

## 4. Capability → seam map

**fits** — the plugin implements existing contracts. **delivered** — a Wildberries card built what Avito needs.
**AF n** — a new framework card of §15. **plugin** — Avito-only code. Framework READ at `9a739379` (2.1.29).

| Capability (G) | Seam in 2.1.29 | Verdict |
|---|---|---|
| Menu, pages, accounts, encrypted secrets, jobs, governor, bulk runs, licence gate, diagnostics, deletion (1–3) | the module | fits |
| Several accounts, one link per product **per account** (2, 9) | accounts table, unique keys of the links table | fits (T7) |
| A connection that opens only part of the rights | `Credential_Limits` (2.1.28): the connection line turns into a warning. Nothing switches a part off: `ROLE_MISSING` pauses the whole account | **AF6** |
| Categories and fields (4) | `Catalog_Schema`, `Field_Definition` (types, `multi`, dictionary) — no conditional rule | **AF7** |
| Values per account and per product (5) | mapping and profile sources; per-link `attribute_overrides` are honoured by the resolver, **no screen writes them**; `Settings_Extension` fields are `select` and `toggle` only | **AF8** |
| Texts assembled from product data (P1, P2, P4) | a mapping source is one value: a fixed text, an attribute, a meta key or a product field | **AF12** |
| Publication as a file (6) | nothing builds or serves a file | **AF1, AF2a–AF2e, AF3** |
| Result without a task number (7) | **delivered** WF2: `Article_Keyed_Lifecycle`, `Import_Deadlines`, `Releases_Reset_Imports` | delivered; cadence **AF4** |
| Link states, late ids, report text at the product (8) | link records; **delivered** WF12 `Link_Notes` | fits / delivered |
| Matching an earlier feed's `Id` to a product (10) | `Card_Matcher` (SKU = article) or, for an adapter with `Sellable_Units`, `Unit_Matcher` with declared `Match_Key`s — **SKU and barcode only** (READ by the critic of PR #2086: `flows/class-match-key.php`, `flows/class-unit-matcher.php`, `flows/class-unit-product-source.php`, `jobs/class-link-jobs.php`). No key and no candidate lookup by WooCommerce product id | SKU shapes delivered (WF3); the product id **AF13** |
| Manual linking on the cabinet list (10) | `Remote_Cards` actions → `Card_Linker` | fits (not tried with this adapter) |
| Taking a linked listing under management (10a) | exporting a linked card re-sends it; no marketplace sentence, no hook for one | **AF9** |
| Export and linking without import (12) | **delivered** WF11: `Capability::CATALOG` | delivered |
| Stock without a warehouse (13) | a missing warehouse stops the send (`Sync_Reason::NO_WAREHOUSE`, `Card_Created_Seeder::NO_WAREHOUSE`); no such capability among the nine of `Capability` | **AF5** |
| Stock of a product without stock management (P10) | such a product is not a stock source (`sync/class-stock-intents.php`) | **AF5** |
| No archive call | **delivered** #2058: marker `Archiveless_Stock_Rules` hides «Архивировать» | delivered (see §5.4) |
| Price send, read-back, markup and rounding (15–16) | `Price_Pusher`, `Price_Rule`, `price_reader()`; batch of 1 | fits |
| Order ingest and data (17–18) | `Posting_Handler`, poll every 10 minutes, nullable buyer | fits |
| Delivery type as a column and filter | **delivered** WF9: `Delivery_Schemes`, `Order_DTO::with_scheme()` | delivered |
| Cancel without reasons (19) | **delivered** WF6a `Reasonless_Canceller` | delivered |
| Seller actions with input, per order line (20) | **delivered** WF6a: `Seller_Actions`, up to 10 fields (`text`, `textarea`, `code`, `select`), `UNIT` target, send-once claims; a scanned code keeps the GS separator on both screens (2.1.28) | delivered |
| A list field whose choices belong to one order (courier ranges) | `Seller_Action_Options::seller_field_options( account, action, field, search )` — no order | **AF10** |
| A deadline on the order row | the orders table has no such column | **AF10** |
| Labels (21) | `Label_Provider` task → file; **delivered** WF7 `Selectable_Label_Format` | fits / delivered |
| Orders the seller delivers, a carrier for them | **delivered** WF9, WD1, WF10 (`Seller_Delivery`, `Carrier_Actions`) | delivered; used by AP12 (Q4). What an Avito `dbs` order gives a carrier is unverified (M17) |
| Notifications (22) | nullable decoder | not used (no order webhook) |
| Money safety (24), autoload profile (25) | — | plugin |
| Merchant wording (26) | **delivered** WF11 `Posting_Wording`, WF8 `Shipment_Wording`. «карточка» stands in about 160 translation calls of the module (READ) and «склад» in 35 (spec-input); no seam for either | **AF11** |

Not used by 1.0: WF1 (prices settle at once), WF3's size units, WF4 price groups, WF5 (a typed `client_id` fits), WF6b
unit orders (an Avito order is one posting with lines), WF8 «Поставки».

## 5. Publication by feed

Words: the merchant reads «файл для Авито» and «автозагрузка», never «фид». This spec says «file» for the document
Avito downloads and «item» for one listing's stored part of it.

### 5.1 The unit and its `Id`

**One sellable unit — a simple product or one variation — is one link and one listing** (D8, I2). Variations of a
product are separate listings; where Avito groups them the items carry a common group value (§7.5).

- The link's article (`offer_id`) is the file **`Id`**: at most 100 characters and never changed (SOURCED) — the
  module's frozen article. An account setting chooses its source for new listings: **the SKU** (default) or **the
  WooCommerce id**, with an optional **prefix per account** (P3). The article is frozen at the first export, so a later
  change of the setting touches only listings not yet exported.
- An adopted listing keeps the `Id` it already has in Avito. A hand-published listing has none and gets a stable
  made-up one, `ad-<listing number>` (I3).
- The Avito listing number is the remote identifier `listing_id`, learned late from the report or the id lookup. Every
  inbound reference is resolved **by `listing_id` first**, then by `Id`.

### 5.2 Export means «put into the file»

The module's export flow is reused unchanged (I4): the merchant exports, the validator checks, the batch job builds
items, and the gateway's **`submit()` stores them** and answers «accepted, no task number» (`Article_Keyed_Lifecycle`).
The result is read by articles from the load report (§10). No remote request happens in `submit()`. The framework
provides the gateway base class and the store (AF1); the adapter builds one item and writes the document around the
items.

A listing «под управлением» is one whose item is in the store. Everything else in §5 follows from that word.

### 5.3 When a stored item changes

An item is rebuilt on export and **by itself** when its product or parent, mapping, profile, account default or
per-product value changes (I5, R6) — the module today queues no export on a product edit (READ; spec-input §2). A
rebuild that fails validation **keeps the last good item** and shows the reason at the product: dropping it would
archive the listing.

**The price is a column of the item, not part of its built text.** It is written by the same calculation that sends
the price through the API (§9), on the same events, so assembling the file loads no product (D7).

**New products.** The module exports what the merchant chooses, by row or by «все по фильтру». A seller who is used to
a feed generator expects new goods of a category to appear by themselves (P7). An account switch «Добавлять в файл
новые товары сопоставленных категорий» does that, **off by default**: a new listing is a publication, which may cost
money on the seller's tariff, and the switch with its sentence is the seller's confirmation D9 asks for (I6, T3).
Categories without a mapping are never exported.

**Categories (P7).** A category is in the file by its mapping and out of it by the account's exclusion list — and the
list is a rule about the **whole file**, not only about new goods. A product of an excluded category is refused by the
export with that reason, and an item already in the file **leaves it** by the rule of §5.4, with the same warning and
under the same hold. Taking the category off the list brings its items back by themselves, with the same `Id`. A
product in several categories is excluded when any of them is (I33).

### 5.4 Leaving and coming back (D6)

The Avito column describes expected behavior from the sources. M6 still needs to verify omission, timing and
reactivation. The sampled `old` responses followed individual cabinet closure (§3.3).

| In the shop | The file | Avito |
|---|---|---|
| Out of stock | item stays | stock 0 by API (§8); without stock access — T1 |
| Product or variation trashed, deleted, or its status is no longer «опубликован» (a disabled variation included, I7) | item marked removed; warning | archived at the next load |
| Its category is put on the account's exclusion list (§5.3) | item marked removed («категория исключена»); warning | archived at the next load; returns when the category is taken off the list |
| Restored or published again | item returns with the same `Id` | reactivated (SOURCED; cost M6) |
| «Снять связь» | item marked removed; the confirmation says the listing goes to the archive | archived |
| «Сбросить состояние», account switched off, licence not in force | unchanged (§5.8) | — |

Today the module acts only on trash and permanent deletion, and **through the stock queue and a warehouse** (READ
`sync/class-stock-intents.php`: hooks `wp_trash_post`, `before_delete_post`, `untrashed_post`;
`flows/class-deleted-product-releaser.php`). Leaving the file must not depend on stock access, and a change of status
to draft, pending or private is not watched at all: AF2a adds both. A link in the module's `archived` state is refused
by the export queue (READ `Wpdb_Link_Store::queue()`), so a listing the shop can bring back returns **by itself** when
the product returns (AF2a). The adapter's stock rules carry `Archiveless_Stock_Rules` — there is no archive call — and
the page offers «Снять с публикации» instead, which is the same «removed» mark.

**The warning of D6** cannot block a deletion. It is an admin notice after the change and a line on the page
«Автозагрузка»: «При следующей загрузке уйдут в архив: …» with the list (I8).

**A sudden mass removal** — an import tool that sets the catalogue to draft, a bulk trash by mistake — would archive
everything in the next load, exactly as D6 says. Decided by the owner (T8, Q7, 30.11.2026): with `removed = previous_count − next_count` (the
listings of the served file against those of the new one), the new file is held **when `removed > previous_count / 2`
and `removed ≥ 20`**: the framework **keeps serving the previous file** and the page asks «Снять
N объявлений с публикации?»; one click confirms. Both numbers are constants with a filter (card AF2e).

### 5.5 The file that would be empty, and closing by date

An empty file is **not processed** (SOURCED, API §3.4), so absence cannot close the last listing. Removed items are
therefore written as **closed items**: the item with a past `DateEnd`, which closes that listing by itself. A removed
item stays in the store, written closed, until a report shows its listing is no longer active (or 30 days pass), then
its built text is dropped and the row stays as a **tombstone**: account, file `Id`, listing number, why and when it was
removed — nothing else. A tombstone does not depend on the link (unlinking and permanent deletion remove the link and
its remote ids — READ by the critic: `Wpdb_Link_Store`, `Link_Detacher`), is kept while the account exists, and is
cleared when the same `Id` comes back under management. It is what reconciliation reads (§11.3). `<Id>STOP</Id>` is never written: how far it reaches across several feeds is unknown (I9).

The same mechanism serves reconciliation (§11.3).

### 5.6 Assembly

- A resumable job streams the stored items to a temporary path and **renames it into place only when complete**. A
  build that failed, was cut short or exceeds a limit leaves the previous file served (D6); the page says since when
  and why.
- Triggered by item changes after a short pause, so that a bulk edit builds once, and once a day (the pause is a
  constant with a filter; proposed 5 minutes).
- Limits: 500 MB, 50 000 ads per file (SOURCED, API §3.1). One file per account. Acceptance: 10 000 items within the
  memory limit.

### 5.7 The URL

Served at an unguessable per-account address, without a login, `no-store`; every fetch is recorded (time, user agent,
answer, bytes) in a capped log, which is how the page shows «Авито скачал файл …». Before the first complete file the
address answers 404, never an empty file. Avito needs ports 80 or 443 and no self-signed certificate (SOURCED): the
connection check says so. M3 confirms ingestion from a static HTTPS file. The proposed PHP/REST address and its
query string and path variants need a live fetch check before selection for Avito. A static HTTPS file under
an unguessable name in the uploads folder is the fallback (I10). It needs server logs to confirm a fetch and
cannot promise the plugin's fetch log. A changed site address or a new token needs a profile update, which the
daily profile check reports (§12).

### 5.8 When the shop stops

| Event | Behaviour | Open |
|---|---|---|
| Licence not in force | no rebuild, no remote write; **the last file stays served**, frozen; a notice says so (I11) | decided (Q8); T9 |
| Account switched off | the same | |
| Account deleted | the deletion preview says the link will stop working and asks the merchant to remove it in the cabinet first; the plugin does not edit the profile on deletion (I12) | T15, M7 |
| Plugin deactivated, site down | the address fails; what Avito does is M7 | T15 |

## 6. Parts switched off by access (D1)

**New seam, AF6.** An optional adapter interface answers, per account, for each **part** — publication, stock, prices,
orders — one of: `available`, `refused` (with the marketplace's own sentence and ours), `unknown`. The framework stores
the answer. Jobs skip a refused part; its buttons and settings stay visible, off, with the reason (the «Заказы
доставки» mechanism); diagnostics list every part; the connection line is a warning while any part is refused
(`Credential_Limits`). An adapter without the interface behaves as today.

**How the plugin learns it** (measured and open cases in §3.3, M1). Only from read calls it makes
anyway — on «Проверить подключение», on the button «Проверить доступ» and once a day — never from a write made to
probe:

| Part | Read | Refused when | The merchant reads |
|---|---|---|---|
| Keys | `POST /token` and `GET /core/v1/accounts/self` | explicit authentication rejection after any applicable renewal | the keys are not accepted. Transport and service errors use their own diagnostics |
| Publication, report, ids of an earlier feed | `GET /autoload/v2/profile` and v4 report reads when needed | 401 or 403 while the keys check answers 200 | Avito's sentence, then: «Обычно это значит, что не подключена подписка «Расширенная» или «Максимальная» либо автозагрузка не включена в кабинете.» |
| Orders, labels, marking | `GET /order-management/1/orders?limit=1` | 403 | Avito's sentence as it is — it names the cause (company data, delivery for business) |
| Prices, listing list | `GET /core/v1/items` | no 200 | Avito's sentence |
| Stock | `POST /stock-management/1/info` for one known listing | a 200 with `{}` supplies no quantity or access verdict | `unknown`: show the requirement and the merchant switch |

Rules that follow from the probe:

- **A refusal of one method never pauses the account and never says «проверьте ключи».** The client renews the token
  once on a 401; if the keys check then answers 200, the 401 is the part's refusal.
- **The cause is not inferred.** The API states no tariff and no subscription; the reason shown is Avito's own text
  plus the usual causes, worded as usual causes (T2).
- **Stock stays `unknown` without a usable read.** Before a listing exists or when a read returns `{}`, show the
  requirement («Остатки Авито принимает только от компаний и ИП с подпиской …») and the merchant switch. M1 and
  M10 still need an eligible listing to establish a positive quantity response and any detectable refusal.
- A refusal is read again at most daily and by the button; a part that turns available starts working without a
  reconnect.

## 7. Listing content

### 7.1 Categories (D4)

Tree and fields come from `autoload/v1/user-docs/…` (the tree remained readable when private autoload reads were
refused — MEASURED), cached by the
catalogue job; a field Avito adds appears after the next refresh, **without a plugin update** (P8). Only the goods
sections of D4 are offered (their node list comes from M2). The category screen and the merchant docs name the 2–3
categories the plugin was checked on and say that others are served from Avito's directory as it is (T16).

**Conditional fields (AF7).** An optional interface beside `Catalog_Schema` gives the rules «visible / required /
hidden when field A has value B» (and/or pairs — SOURCED). The mapping screen hides what must stay empty and the
validator asks for what became required.

### 7.2 Where a value comes from (D8, D11)

Four levels, the nearest wins: **the product's own value → its parent product's → the category mapping → the account
default**. AF8 adds the two missing ends: account defaults for adapter-declared fields (text, choice, several choices)
and an editor of per-product values on the product tab, writing the overrides the resolver already honours.

- **Address** is required; one per account is the default, a mapping or a product replaces it (D8). Contact fields,
  `AdType`, `Condition`, delivery options and delivery dimensions use the same levels.
- **ТН ВЭД, ОКПД 2, GTIN and the document fields** map to product attributes or meta through the existing sources
  (D11).
- **Additional fields (P8).** Every mapping and every product has «Дополнительные поля»: lines `Тег = значение`,
  written into the item as they are. This is the way to send a field the directory does not list yet. Paid tags are
  refused there (§7.6).

### 7.3 Texts (P1, P2, P4, P5)

Texts are assembled by rules set per account (framework card AF12; the limits and the allowed HTML are the adapter's).

- **Title** = the product name; with «Добавлять значения атрибутов вариации в название» on, a variation's own values
  follow it (P1). Over 50 characters the name is cut at a word boundary **before** the attribute values, which must
  survive because they tell variations apart; the product shows «Название сокращено до 50 знаков» and a per-product
  title replaces the rule (I13). No price or contacts (validator).
- **Description** = blocks in the order the merchant sets, joined by a separator (default `<br>`) (P2):
  - the text: none, short, full, short + full, or full + short; a variation's own description first when it has one;
  - the attributes, one per line: variation attributes first, then the others. For a variation, a variation attribute
    shows **only this variation's value** — the full list of a global attribute makes Avito see variations as
    duplicates;
  - a free text of the account.
- **Hidden parts (P4).** Everything between the merchant's own tags is dropped before the text is used; default tag
  `hide` (`<hide>…</hide>`), the list is a setting. Typical use: one size table written into every variation.
- The result is cleaned to Avito's allowed tags (`p`, `br`, `strong`, `em`, `ul`, `ol`, `li`) and checked against 7500
  characters; an over-long text is a validation reason, not a silent cut.
- A regular-expression filter in the settings (P5, optional by the partner's own word) is **not** a 1.0 screen: the
  merchants this product is written for do not write expressions. The assembled title and description pass through
  filters (`woodev_marketplace_{id}_listing_title`, `…_listing_description`), which is where a developer does it (I14).

### 7.4 Photos (P6)

A variation uses **its own gallery** when it is not empty (its main image first), otherwise the product's main image
and gallery — WooCommerce core's variation gallery; its storage key is read from the WooCommerce source in AP3, not
recalled (UNVERIFIED here). At most 10, JPEG or PNG, ≤ 25 MB (SOURCED). WebP and other formats are converted to JPEG
files served from the site; a changed picture gets a new URL, because Avito does not download an unchanged URL again
(SOURCED, M12).

### 7.5 Delivery options and grouping (P9, P13)

- **Delivery options** are a several-choice field (`<Delivery><Option>…`), set at the account, a mapping and a product
  like any other value (§7.2). The file may offer every option Avito lists, the seller's own delivery included: D3
  limits what the plugin **does with orders**, not what a listing offers.
- **Grouping.** Variations of one product carry a common group value — the parent's `Id` by the rule of §5.1 — in the
  tag the category's directory gives for it (`MultiItem` and the group identifier; exact tags M2). An account switch
  «Объединять вариации в одно объявление, где Авито это умеет», on by default.

### 7.6 Fields that cost money (D9)

Never offered and never written: `AdStatus`, every `Promo…` field, any other paid option, and a `ListingFee` other
than `Package`. `ListingFee` is written as `Package` — the value both official pages agree on (C2, M5). The same list
is refused in «Дополнительные поля» with the sentence «Платные услуги Авито плагин не заказывает: настройте их в
кабинете Авито». The partner asks for exactly these among his per-category parameters (P8); the owner keeps them out of 1.0 (T4, Q3).

## 8. Stock (D6)

- **No warehouses (AF5).** A new capability, `Capability::NO_WAREHOUSES`: the pair's warehouse is `0`, «the listing
  itself». Today a missing warehouse stops the send in the intents, the created-card seeder, the read-back and the
  reasons, and every screen asks for a choice (READ). All of it treats `0` as a real destination and shows no warehouse
  control or word. `Stock_Pusher` keeps its signature and receives `0`; `sync_state.warehouse_id` is already `NOT NULL
  DEFAULT 0`, so no schema change.
- **Write** `PUT /stock-management/1/stocks`, ≤ 200 lines, by `listing_id` (0…999 999). Without a listing number yet,
  the line waits (`NOT_READY`). **Read** `…/info`, 10 ids per request (C4: the smaller figure), through
  `Reports_Read_Requests`. A 200 with `{}` leaves the quantity unknown (§3.3). The live write trial needs a
  readable baseline that can be restored.
- **A product without stock management (P10).** In stock → the account's number «Количество для товаров без учёта
  остатков» (default 10, I15); out of stock → 0. AF5 adds the optional seam: today such a product is no stock source.
- **Formula `wc_only`** (I16): the WooCommerce order created for an Avito order already takes the units from the shop
  stock, and the read returns «quantity less reserved» with no reserved figure (SOURCED), so the other formula has no
  input. M10 confirms or changes it; it is one adapter value.
- «Несколько штук» off means one order per listing, then the archive after payout (SOURCED, API §5); whether an API write
  switches it on is M10. Categories without quantities show Avito's refusal at the product.
- **A seller who may publish but may not send stock** (no company status) cannot write 0, so D6's first half cannot be
  done for him: **T1**. Decided by the owner (Q1, 30.11.2026): an account setting, shown only while the stock part is not available — «Когда
  товар закончился: оставлять объявление / снимать с публикации и возвращать при поступлении»; default «оставлять»
  with the plain line «Остатки не передаются: …; закончившийся товар останется в продаже на Авито». The
  default is looked at again when M6 shows what bringing a listing back costs.

## 9. Prices (D7)

The module's price rule gives markup (none, fixed, percent) and rounding; Avito takes whole rubles, the adapter rounds
**up** (I17). API: `update_price`, one listing per call, 150 a minute, for any linked listing whose price sync is on —
the documented requirement is keys. M11 verifies the write and rollback for one active listing with scheduling
off. Operation without a subscription and support across categories remain unverified. File: the same figure,
a column of the item (§5.3). No old price is sent.

Sources disagree whether an API edit survives the next load (C7), and a file downloaded before a change may be
processed after it. So after each processed upload the plugin runs the module's price read-back for that account and
queues the listings whose price differs from the shop's (I18; M11 decides whether it stays) — T11.

Whether stock and price go to a linked listing **before** it is under management follows the module's existing
switches, «sync on link» included; the confirmation of linking already names the effect (T13).

## 10. Load report and listing states

- A job reads the upload history every 15 minutes (I19; autoload reads are limited to 10 a minute, refusals counted —
  MEASURED on v4 report reads). It reads the ads of `current` / `last_successful` (100 a page) as reports become
  readable and revisits a processing report for row changes. In M4 both rows changed state while the overall
  report remained `processing`. It stores,
  per link: section, `avito_status`, messages, public URL, listing number, end date. Per-ad detail exists **only** for
  those two uploads (SOURCED), so each is read when it appears.
- `read_import_by_articles()` answers **from that store**, without a request. An entry settles an export only when its
  upload started after the item's current version was first served (I20).
- **Deadlines.** A schedule may run on few weekdays and processing may take 24 hours longer (SOURCED): the adapter
  proposes `Import_Deadlines` of 8 days for both (I21), and `Releases_Reset_Imports`. The trial yielded no
  settled report latency. The deadline remains provisional in S0.
- **Cadence (AF4).** A task is polled every minute for ten minutes, then every five, until its deadline (READ
  `jobs/class-poll-task-runner.php`): 10 000 ads are 100 tasks and about 28 800 idle runs a day for 8 days. An
  optional interface beside the lifecycle — the shape of `Price_Task_Schedule` — names a slow cadence, and the report
  job wakes the open tasks when a new upload is stored.
- **States.** `active` → created; `blocked`, `rejected` → an error with Avito's text; `old`, `archived`, `removed` for
  an ad **still in the file** → a note with that status (`Link_Notes`), not the module's `archived` state. A report
  that arrives after a task's deadline still moves the link to its real state (AF2d). The exact table follows M4.
- Messages show at the product and in the products table; a warning does not hide that the ad is live. The help line
  beside a «дубль» refusal says that Avito treats similar listings as duplicates and that this is its ordinary
  behaviour, not a fault of the shop (P4).

## 11. Existing listings (D5)

### 11.1 Linking

1. The cabinet list reads `GET /core/v1/items` for every status by name (25 a minute; it has no SKU and no `Id` —
   MEASURED shape), and asks the id lookup of the autoload API for the file `Id`s — **only with publication access**.
2. **Automatic linking** is the module's «Связать по артикулу», started by the merchant (I22). The adapter takes the
   WF3 path — it implements `Sellable_Units`, so `Unit_Matcher` runs with the keys it declares — and strips the
   account prefix before it builds them. Three shapes of an earlier `Id` are promised (§5.1, P3):
   - the SKU, and the prefix + SKU — a SKU key, **delivered** by WF3;
   - the prefix + **WooCommerce id** — **not delivered**: a match key is a SKU or a barcode, and candidates are
     looked up by those two only. Passing the number as a SKU key finds nothing, or the wrong product: with product
     42 (SKU `BLUE`) and product 17 (SKU `42`), the old `Id` `shop-42` would link product 17, and taking it under
     management would replace that listing's content with another product's. Card **AF13** adds the product-id key
     and its lookup.

   Which shape applies is the account's `Id` source (§5.1): a SKU account never tries the product-id key and the
   reverse, so `42` is never read both ways. An `Id` that fits no product, or more than one, is a reported conflict
   and links nothing.
3. Without publication access no `Id` is known and **only manual linking works** (T12): the merchant picks the product
   on the existing screen. Such a seller cannot take a listing under management either — the file needs the same
   access — so for him linking serves prices only.
4. Before an account's first publication, if the cabinet list holds active listings without a link, the page warns
   that exporting the same goods may create duplicates, which Avito blocks (I23).

### 11.2 Taking under management

«Экспортировать» on a linked listing. The validator requires every required field; a confirmation from the new seam
(AF9) says that the description, photos and fields will be replaced by the shop's (D5); the item carries `AvitoId`;
the profile gets our link beside the others (§12). The merchant is told to **remove the adopted ad from the earlier
generator's file**, and that removing that whole link before every ad is adopted archives the rest. What two files
with one `Id` do is M8. What happens to paid options the ad had is M9 (T3).

Import into products is not possible (G 11): the adapter declares `CATALOG` without `IMPORT_PRODUCTS`.

### 11.3 Reconciliation (P14)

A listing taken out of the file and activated again by hand in the cabinet stays live, and nothing in the file closes
it. The daily listing read compares the active listings with the removed items and the
**tombstones** of §5.5 — so it also finds a listing activated months after its item was cleaned up, and one whose
product was deleted for good or unlinked: **active on Avito, removed in the shop**. They are listed on the page
«Автозагрузка» with the action «Снять с публикации» (row and bulk), which writes the closed item of §5.5; an account
switch «Снимать такие объявления автоматически» does it without the click, **off by default** (I24). Whether a past
`DateEnd` closes a hand-activated ad is M6; if it does not, the list stays and the action becomes a link to the
cabinet.

## 12. Autoload profile and money (D9)

- The proposed profile update is **read, merge and write back**, preserving all other links and settings.
  Keep profile writes gated until M3 demonstrates a reversible round trip. The read returned an unset
  `report_email` as `null`, while the write schema requires a string, and the behavior of
  `allow_pay_over_limit` on update is undocumented (§3.3, PR #2314). The cabinet offered five links, an
  earlier reference gave three, and the trial used one. The effective limit remains open.
- The schedule is shown as it is. It is written only after the merchant confirms the exact days, hours and number per
  slot; the plugin never changes an existing schedule by itself.
- No profile yet → the merchant creates it and accepts Avito's rules in the cabinet; the plugin does not send
  `agreement` on his behalf (I25).
- A daily read reports: our link missing or pointing elsewhere, autoload off.
- **«Загрузить сейчас»** (≤ once an hour) confirms first: the schedule's publication limits do not apply, so
  everything publishable is published and may use up the placement package or the view budget.
- A profile write is a remote write: recorded by `First_Remote_Write` and behind the licence gate.

**What «the plugin does not spend money» means** (confirmed by the owner, Q2, 30.11.2026; T3): the plugin (a) writes no paid field and calls no
paid-service method; (b) publishes only what the merchant exported or switched on; (c) changes the schedule and starts
a load only on a confirmed click. It **cannot** promise that publication is free: on a tariff paid by views or by
placements a published listing costs money through the tariff itself, a package runs out, and a returned listing may
be charged again (M5, M6). The first export on an account says so once, in words, before anything is put into the
file.

## 13. Orders (D3, D11)

Only for accounts whose orders part is available (§6): a company or sole trader with delivery for business.

### 13.1 Ingest

Polling only (no order webhook — SOURCED): the posting job, every 10 minutes, reads `GET /order-management/1/orders`
(20 a page) for new orders by status and creation date, and re-reads open ones by id (≤ 20), because the date filter
is the creation date. **One Avito order is one WooCommerce order**; the API `id` is the external id, `marketplaceId`
the number shown to people. A line is matched by `items[].id` (expected to be the file `Id`, M13), else by
`listing_id`. Money: line totals are the goods' prices; commission, discount and «to receive» are kept in order meta
and shown in the details box (I26). Several accounts each poll their own orders.

The delivery type is the order's **scheme** (`Delivery_Schemes`), so «Заказы» gets the column and the filter:

| `delivery` type | Scheme shown | In 1.0 |
|---|---|---|
| `pvz` | Пункт выдачи | ingested, actions of §13.3, labels |
| `postamat` | Постамат | ingested, actions of §13.3 |
| `courier` | Курьер Яндекса | ingested, courier time |
| `dbs` | Доставка продавца | ingested as an order the seller delivers; «Указать трек-номер», «Оформить доставку» (§13.6; owner, Q4) |
| `rdbs`, `cnc` | Курьер продавца · Самовывоз | ingested, stock reduced, **no actions**: «Действия с этим заказом — в кабинете Авито», its deadlines shown (D3, T14); buyer data where Avito gives it |
| unknown | the raw value | as the previous row |

The type enum in the specification is incomplete (C8): M13 fixes the reading. A partner-delivery order has **no
buyer** and is created without one.

### 13.2 Statuses

| Avito | Module status |
|---|---|
| `on_confirmation` | new |
| `ready_to_ship` | awaiting shipment |
| `in_transit` | delivering |
| `delivered`, `closed` | delivered |
| `canceled` | cancelled |
| `in_dispute`, `on_return` | arbitration |

The adapter keeps Avito's own names through `Posting_Status_Names`; `on_return` and the return statuses are
**interpretation** I27 until M13.

### 13.3 Actions and deadlines

| Action | Call | When offered |
|---|---|---|
| «Подтвердить» (row, bulk) | `applyTransition` `confirm` | pickup point, parcel locker and the seller's own delivery (`dbs`), while Avito lists it in `availableActions` |
| «Выбрать время курьера» | `getCourierDeliveryRange` → `setCourierDeliveryRange` (which confirms) | courier |
| «Отменить» | `applyTransition` `reject`, no reason (`Reasonless_Canceller`) | partner types and `dbs`, while available |
| «Честный знак», «Отозвать коды» | `markings` | before confirmation (§13.4) |

- **AF10, choices of one order.** The poll stores the ranges of courier orders that await confirmation (refreshed at
  most hourly, I28), and the new optional interface hands the dialog the choices **of that order**; opening it calls
  nothing, as today. A range Avito refuses as stale is reported and read again.
- **AF10, the deadline.** Missing a required action's deadline **cancels the order** (SOURCED). `confirmTill` and
  `shipTill` show in the details box and, with AF10, under the status in the «Заказы» table. The plugin **never
  confirms by itself** (I29).
- The table's second column is headed by the posting noun; «заказ» would repeat the first column. `Posting_Wording`
  answers «заказ на Авито» (I30).

### 13.4 «Честный знак» (D11)

A `UNIT` action on an order line, with up to ten `code` fields — the declared maximum of an action equals Avito's ten
codes per item (READ `Seller_Action`; SOURCED). Offered **before** confirmation; for a courier order therefore before
the time is chosen. An action Avito marks `required` and not yet done keeps «Подтвердить» off with the reason.
«Отозвать коды» sends the empty list. A scanned code keeps its GS separator on the order screen and in the table
(2.1.28). Codes are never logged and are kept only while the order is open.

### 13.5 Labels

`Label_Provider` as it is: create the task, download the PDF (pending until it exists, M15). **Pickup-point orders
only**; other rows show the button off with that reason. A6 or thermal 58×40 is an account setting
(`Selectable_Label_Format`). 50 orders per request (C3: the smaller figure); the once-a-minute extended method is not
used.

### 13.6 Orders of the seller's own delivery (`dbs`) — owner, Q4

In 1.0 by the owner's answer of 30.11.2026, which amends D3 for this one type; `rdbs` and `cnc` stay view-only. Card
AP12. The released framework parts are reused (WF9, WD1, WF10), but **what an Avito `dbs` order gives them is not
established**, so the part is written in two levels (I34).

**Level 1 — committed.** It needs nothing beyond the order's own fields.

- The order carries `Order_DTO::with_delivery( Seller_Delivery )` with what Avito gives for `dbs`: the buyer's name
  and phone (after payment — SOURCED, API §6.1) and the delivery block — the service and its pickup point. It is an
  ordinary WooCommerce order whose recipient, phone and address the manager can edit (WF9's seed-then-leave-alone
  rules).
- **Confirmation and cancellation are the plugin's**, by the same actions as for partner delivery (§13.3): a new `dbs`
  order waits in `on_confirmation` with a required `confirm` and the deadline `confirmTill`, and `applyTransition`
  takes `confirm` for `dbs` and `reject` for every type (SOURCED, API §6.2). Both are offered while Avito lists them in
  `availableActions`; the deadline shows like the others. Nothing of a `dbs` order is left to the cabinet.
- «Указать трек-номер» (`setTrackingNumber`, one text field), by row and from the order. Avito requires it for `dbs`;
  its refusals (`incorrect_number`, `already_set`) show at the order and its deadline (`setTrackingNumberTill`) like
  the others (§13.3).

**Level 2 — the convenience, conditional on M17.** «Оформить доставку» (WD1, through `Carrier_Actions`), so that a
CDEK or Yandex shipment replaces the waybill typed by hand and its number goes to Avito by itself. Three assumptions
are **UNVERIFIED**; the Wildberries work does not prove them:

| Assumption | Why it is open | Check |
|---|---|---|
| The order names a destination our delivery plugin can use | The API gives a buyer **address only for `rdbs`**; a `dbs` order gives a **pickup point of the seller's partner service** (API §6.1). WF9 stores the address the adapter hands it and translates nothing (READ by the critic: `flows/class-seller-delivery-writer.php`). No mapping from Avito's point to a CDEK or Yandex point is known | M17 |
| The adapter can read the shipment's tracking number | WF10 sends the hand-over action **without input** (READ by the critic: `flows/class-carrier-bridge.php`), so the adapter must find the number itself | AP12, against `Carrier_Bridge` and the order's shipment data |
| Avito accepts the number of a shipment the shop made | Whether the service must be the one the buyer chose, and how Avito checks the number, is not documented | M17 |

What follows from each outcome, so that no answer needs a redesign:

- No usable destination in the order → the wizard opens with the recipient, and the pickup point's text as a notice,
  and **the manager chooses the point** there, as he does today in the carrier's cabinet. Still one card.
- A real mapping from Avito's point to the carrier's point proves possible and worth it → a **second card**,
  estimated at S0; it is not part of AP12.
- The number cannot be read, or Avito refuses it → «Оформить доставку» is not offered for these orders and level 1
  stays: the merchant types the number.

## 14. The design partner's fourteen requirements

Source: #1986, the partner's brief of 28.11.2026. **1.0** — built, where; **later** — after 1.0, why; **rejected** —
with the reason.

| P | Requirement | Verdict | Where / why |
|---|---|---|---|
| 1 | Variation attribute values appended to `<Title>` | **1.0** | §7.3, AF12, AP3 |
| 2 | Description from blocks with a separator; only the exported variation's values of a variation attribute; a free text block | **1.0** | §7.3, AF12, AP3 |
| 3 | `Id` = WooCommerce id or SKU; optional prefix per account | **1.0** | §5.1, §11.1, AP2; matching an old `Id` built from the WooCommerce id needs AF13 |
| 4 | Text inside own tags (`<hide>…</hide>`) removed; say plainly that «дубль» refusals are ordinary | **1.0** | §7.3; §10 and the merchant docs |
| 5 | Regular-expression text filter (optional) | **later** as a screen; **1.0** as a developer filter | §7.3, I14 — the audience is a WordPress novice |
| 6 | Images: the variation's gallery, else the product's | **1.0** | §7.4, AP3 |
| 7 | Include / exclude WooCommerce categories | **1.0** | §5.3–5.4: a category is in by its mapping and out by the account's exclusion list — for new goods and for items already in the file; the auto-add switch |
| 8 | Avito parameters per category, with own field / value pairs; ideally the field list from Avito | **1.0**, except paid fields | §7.1 (directory, no plugin update), §7.2 («Дополнительные поля»). Paid placement and paid service: **T4, Q3** |
| 9 | Several delivery options, globally and per product | **1.0** | §7.5, AF8 |
| 10 | Stock: managed as it is; «Несколько штук в наличии» for unmanaged products | **1.0** | §8, AF5 |
| 11 | Discount mailing as a dialogue, with a balance check | **later**, own research card | T6; owner, Q5: promotion and messages (D1, D10), spends money (D9), the API is not researched and by his own word unstable |
| 12 | Order import is unavailable to private-person accounts | **1.0** (as a fact the plugin states) | §2, §6: the orders part is off with Avito's reason |
| 13 | Grouping of variations (`group_id`) | **1.0** | §7.5; tags from M2 |
| 14 | Reconcile listings removed from the file but activated by hand | **1.0** | §11.3, the tombstones of §5.5; depends on M6 |
| — | Several accounts — «only as an `Id` prefix for now» (the first letter asked for orders from every account) | **1.0**, as the module offers them | §2, T7, Q6: each account has its own file, prefix and order poll |
| — | Orders with the seller's own delivery, waybills in CDEK by hand (first letter) | **1.0** (owner, Q4, 30.11.2026): the tracking number; «Оформить доставку» conditional on M17 | §13.6, T5 |

## 15. Framework extensions

Every card: keeps Ozon Seller 2.0.x and Wildberries Seller behaving (their tests stay green; a **fake feed
marketplace** proves the new path); adds only **new optional interfaces**, capability constants and classes — no new
argument on an existing adapter method
([gotcha](../gotchas/a-method-added-to-an-adapter-interface-fatals-released-plugins.md)); changes the schema only
additively with a `Schema::REVISION` step (9 on main); touches no delivery code. Interface names are proposals the
card may refine.

| Card | Problem | Design | For Ozon and Wildberries |
|---|---|---|---|
| **AF1 — File publication** | G 6 | A gateway base whose `submit()` stores items; table `feed_items` with the price as its own column; an optional `Feed_Document` on the adapter (document head and tail, one item with its price, a closed item, limits); resumable streamed assembly with an atomic swap; the per-account address; the fetch log | unused: no table write, route or job without the interface |
| **AF2a — Leaving and returning** | §5.4–5.5, §5.8 | Items leave on trash, deletion, status change, unlink and category exclusion, independent of stock; closed items and the never-empty rule; tombstones; return without the `archived` dead end | unused |
| **AF2b — Fresh content and price** | §5.3 | Rebuild on changes of the product, its parent, the mapping, profile, defaults and per-product values; the last good item kept; the price column written by the price path | unused |
| **AF2c — New products by themselves** | §5.3 | The auto-add switch for mapped categories; the exclusion list | unused |
| **AF2d — Late reports** | §10 | A service by which a result that arrives after a task's deadline moves the link to its real state | open to both |
| **AF2e — Hold of a shrunk file** | §5.4 (owner, Q7) | With `removed = previous_count − next_count`, a build is held until the merchant confirms when `removed > previous_count / 2` and `removed ≥ 20` | unused |
| **AF3 — Page of the file** | no screen for any of this | A records and settings page offered to a file marketplace, titled by the descriptor («Автозагрузка»): address and state, last build and its errors, fetches, last upload summary, «уйдут в архив», the reconciliation list, the actions the plugin declares (profile, schedule, upload) | unused |
| **AF4 — Import poll cadence** | §10 | An optional interface beside the lifecycle (the shape of `Price_Task_Schedule`) and a «results arrived» call that wakes open tasks | open to both; default unchanged |
| **AF5 — No warehouses; stock of unmanaged products** | G 13, P10 | §8 | Ozon and Wildberries keep their warehouses; the unmanaged-stock seam is open to both |
| **AF6 — Parts per account** | D1 | §6 | open to Wildberries' token categories |
| **AF7 — Conditional fields** | G 4 | §7.1 | open to both |
| **AF8 — Account defaults and per-product values** | G 5 | §7.2; a text and a several-choice field for `Settings_Extension` | open to both |
| **AF9 — Sentence before taking a listing over** | G 10a | An optional adapter interface: a sentence, or a refusal, for exporting a link the plugin did not create; shown by the product tab, the table and bulk runs | none |
| **AF10 — Choices of one order; order deadline** | §13.3 | An optional interface beside `Seller_Action_Options` that receives the order; an optional deadline shown under the status in the table and in the details box | open to both |
| **AF11 — The listing noun** | G 26 | An optional descriptor interface, as `Posting_Wording`, for the card noun («объявление») and its forms; with `NO_WAREHOUSES` no warehouse word is shown; the marketplace's name only from the descriptor | Ozon and Wildberries keep «карточка» and «склад» |
| **AF12 — Assembled texts** | P1, P2, P4 | A mapping source «собранный текст»: blocks, separator, variation-attribute rule, removal of the merchant's own tags, the two filters; settings per account through the settings extension | open to both |
| **AF13 — Match by WooCommerce id** | §11.1 | A `Match_Key` kind for the product or variation id, its candidate lookup and its place in `Unit_Matcher`; an adapter that declares no such key is matched as today | open to both |

**R1 and a single consumer.** The file model has one consumer today. It still belongs to the framework: stored items,
assembly, the address and the lifecycle hold nothing of Avito, and R1 says so (T17). The card keeps it small by
building only what §5 names.

D12 «designed for both»: what Wildberries and Avito shared in the research — results without a task number, catalogue
gating, cancel and actions, posting wording, dead contracts, seller-delivered orders — is **already built**. The
cards above are Avito's; each seam that is general is written for any marketplace.

## 16. Plugin parts

Namespace as in §2, include-based autoloader as in Ozon Seller.

- **Connection.** `client_id` (typed identifier) and `client_secret`; `POST /token`, valid 24 hours, no refresh token
  — cached, renewed once on a 401, never logged. `GET /core/v1/accounts/self` gives `user_id` → `seller_id`; a second
  account of the same `user_id` is refused (I31: several keys may exist for one cabinet, and two accounts would fight
  over one profile). Health, parts (§6), buckets, licence, diagnostics without secrets.
- **Catalogue and mappings** (§7.1–7.2) · **items, texts, photos, document writer** (§5, §7) · **profile, schedule,
  upload, money safety** (§12) · **report reader and notes** (§10) · **cabinet list, matching, adoption,
  reconciliation** (§11) · **stock and price writers and readers** (§8–9) · **order handler, schemes, status map,
  actions, deadlines, markings, labels** (§13).

## 17. Admin pages

PHP-driven React pages of the module; every table follows the «Заказы доставки» mechanisms (R3), and each UI brief
names its counterpart there and requires a real-browser look at every screen. Words for the merchant: «объявление»,
«остаток», «файл для Авито», «автозагрузка».

| Page | Content |
|---|---|
| **Товары** | «Товары сайта» and «Объявления на Авито»: state, load messages, link to the listing, why a part is off |
| **Заказы** | Rows with the scheme, the deadline, the actions of §13.3, labels |
| **Автозагрузка** (AF3) | The file, its address and state, Avito's downloads, the profile and schedule, last load, «Загрузить сейчас», listings about to be archived, the reconciliation list, a held file (Q7) |
| **Сопоставление** | Categories with conditional fields, «Дополнительные поля», profiles |
| **Инструменты**, **Диагностика** | The module's, plus «Проверить доступ», the state of every part, buckets and queues |
| **Настройки** | Accounts: keys, `Id` source and prefix, default address, contact and delivery options, text rules, auto-add and exclusions, unmanaged-stock number, the out-of-stock choice (Q1), label format; sync |
| **Аналитика** | The shared page, unchanged |

## 18. Data model

The module's per-plugin table set, plus (additive, empty for other marketplaces):

| Addition | Card | Holds |
|---|---|---|
| `feed_items` | AF1, AF2a | account, article, link, the built item, the price, state (included, removed and why, closed until), last build error, when this version was first served. Outlives its link: as a closed item while §5.5 needs it, then as a tombstone (account, `Id`, listing number, reason, time) for as long as the account exists |
| file state and fetch log | AF1 | per account: address token, current file, build time and error, a held build, a capped list of fetches |
| per-account part states | AF6 | part, state, the marketplace's sentence, when learned |

**Plugin-owned:** a report table (per link: upload, section, status, messages, URL, end date); remote id
`listing_id`; order meta (shown number, deadlines, available actions, courier ranges, money breakdown, marking
states); account settings (§17). The secret is encrypted in the accounts table; no option holds a secret. Files live
in an uploads folder of the plugin under unguessable names and are removed on uninstall.

## 19. Errors, limits, tests

### 19.1 Error classification

| Answer | Class | Merchant sees |
|---|---|---|
| Explicit credential rejection by the token or account check after any applicable renewal | auth failed → account paused | the keys are not accepted |
| 401 or 403 on a part's method while the keys check passes | that part refused (§6); the account keeps running | the reason at the part |
| 403 otherwise | permanent for the call | Avito's text |
| 404 on a report or a listing | «none yet» / gone | nothing, or the state |
| 429 | throttled; wait by the headers where given | nothing unless it lasts |
| 200 with a per-line stock error | verdict per line | the reason at the product |
| Order action refused (`incorrect_number`, `already_set`, …) | business refusal, not retried | the reason at the order |
| Report messages | stored per link | at the product |
| 5xx, timeout | retry with the module's backoff | nothing unless it lasts |

### 19.2 Limits

Per minute unless otherwise stated. The measured values are response headers for the sampled methods, including
the order-list refusal. Sourced values and design caps guide polling and validation pending live confirmation.

| Group | Limit | Note |
|---|---|---|
| Autoload reads (profile, reports, id lookup) | **10** | MEASURED for v4 report reads, including refusals. Use as the conservative budget for the wider group pending verification |
| Listing list | 25 | MEASURED |
| Listing info | 500 | MEASURED |
| Order list | 500 | MEASURED |
| Stock write · stock read | 100 · 100 | 200 lines · 10 ids |
| Price | 150 | one listing a call |
| Order actions, courier ranges | 100 | C5: the lower figure |
| Labels | 1000 | 50 ids (C3) |
| Upload | 1 an hour | |
| Token, autoload writes | not stated | 10 a minute until M16 (I32) |

Observed token responses carried no numeric quota. Effective token and autoload-write limits (M16), the
profile's effective link limit (M3), and the report lookup batch limit (M4) remain open. The 10 min 03 s sample
in §3.3 measures fixture modification to report start. It supplies no downloader or settlement deadline.
Real order deadlines remain with M13–M15/M17; the polling intervals in this spec are design settings.

**Worst case per account per day** (10 000 listings, 100 open orders): token about 1 · access check 4 · orders 144
polls × (new pages + 5 id reads) ≈ 900 · courier ranges at most 24 per waiting courier order · upload history 96 ·
report pages 100 per newly processed upload (10 minutes of the autoload bucket), up to 200 when `current` and
`last_successful` differ · listing list about 100 pages per status asked, daily plus on demand · profile 1 · stock
reconcile about 1 000 reads, writes by change (a full resend is 50) · prices one per change (a full resend 10 000,
about 67 minutes). Every automatic call backs off and stops at a cap; nothing here goes to woodev.ru.

### 19.3 Tests

- **Unit and contract** (PHPUnit with Brain Monkey, no network): a fake file marketplace with positive and negative
  controls — an interrupted build serves the old file; a failed item keeps its last version; trash, draft, restore,
  delete and unlink in every order; the emptied file carries closed items and never `STOP`; a shrunk file is held and
  released by the click; a tombstone survives the clean-up, an unlink and a permanent deletion, and reconciliation
  finds its listing active again; an excluded category takes its stored items out and re-inclusion returns them; the
  product-id key links product 42 and not the product whose SKU is `42`; no paid tag can be written, from a mapping or from «Дополнительные поля»; a report older than
  the served item settles nothing; a refused part skips its jobs and a 401 on it pauses nothing; a pair with warehouse
  `0` is sent and Ozon's warehouse paths are unchanged; conditional rules; value precedence over four levels; the text
  rules (a variation shows only its own value; hidden tags; the 50-character cut keeps the attribute values); a stale
  courier range.
- **Golden documents** for the checked categories, checked once by hand with Avito's XML checker (M4). Measurement
  pairs are the fixtures; where the documented shape and an observed one differ, S0 states which wins.
- **Load:** 10 000 items assembled within the memory limit.
- Jest, phpcs, phpstan, `lint:i18n`, `lint:docs`; delivery tests untouched.
- **Live acceptance** only under the rules of §3.2, repeated in every brief; the acceptance report lists what was not
  proven. The design partner runs the feed on his own goods before the release. The coordinator looks at every admin
  screen in a real browser before «ready».

## 20. Registers

### 20.1 Unverified facts

Open measurements for 1.0 are tracked in M1–M17 of §3.3. Outside them: the legal reading of terms 1.1,
2.2 and 2.7 (the support letter); category specifics beyond the checked ones; the manual-linking path with this
adapter (AP6, on the rig); the storage key of WooCommerce's variation gallery (AP3, from the WooCommerce source);
and the discount-mailing API (unresearched).

### 20.2 Interpretations (the coordinator may revisit)

| # | Interpretation | Where |
|---|---|---|
| I1 | Working name and placeholder identifiers, frozen before release | §2 |
| I2 | «One product» in D8 is one sellable unit; a variation is its own listing | §5.1 |
| I3 | A made-up `Id` `ad-<number>` for a hand-published listing; resolve by listing number first | §5.1 |
| I4 | The file is built on the export flow; `submit()` stores | §5.2 |
| I5 | Items under management follow shop edits by themselves | §5.3 |
| I6 | Auto-add of new products is a switch, off by default | §5.3 |
| I7 | «Unpublished» is any status but «published», a disabled variation included | §5.4 |
| I8 | D6's warning is a notice after the change and a list on the page, not a block | §5.4 |
| I9 | Removed listings are closed by a past `DateEnd`; `STOP` is never used | §5.5 |
| I10 | The address is served by PHP with a fetch log; a static file is the fallback | §5.7 |
| I11 | Without a licence the last file stays served, frozen | §5.8 |
| I12 | Account deletion does not edit the autoload profile | §5.8 |
| I13 | A long title is cut before the attribute values; a per-product title replaces the rule | §7.3 |
| I14 | The regular-expression filter is a developer filter, not a setting | §7.3 |
| I15 | Unmanaged in-stock products send the account's number, default 10 | §8 |
| I16 | Stock formula `wc_only` | §8 |
| I17 | Price rounded up to a whole ruble | §9 |
| I18 | Prices re-compared after each processed upload | §9 |
| I19 | Upload history every 15 minutes | §10 |
| I20 | Only an upload started after the served version settles an export | §10 |
| I21 | Proposed import deadlines of 8 days, pending S0 | §10 |
| I22 | D5's «automatically» is the merchant-started linking run, the account's `Id` source chooses the match key | §11.1 |
| I23 | A duplicate warning before the first publication | §11.1 |
| I24 | Reconciliation is a list with an action; the automatic switch is off by default | §11.3 |
| I25 | The plugin does not accept Avito's autoload rules for the merchant | §12 |
| I26 | Commission and discounts are shown, not turned into order lines | §13.1 |
| I27 | Mapping of dispute and return statuses | §13.2 |
| I28 | Courier ranges stored by the poll, at most hourly | §13.3 |
| I29 | No automatic confirmation | §13.3 |
| I30 | The posting noun is «заказ на Авито» | §13.3 |
| I31 | One account per Avito cabinet | §16 |
| I32 | 10 requests a minute where Avito states no limit | §19.2 |
| I33 | The category exclusion list covers items already in the file; any excluded category of a product excludes it | §5.3 |
| I34 | Own-delivery orders in two levels: the tracking number committed, «Оформить доставку» conditional on M17 | §13.6 |

### 20.3 Tensions

Each row: what pulls against what, the resolution, and who decides. **The owner answered every question of §22 on
30.11.2026, each by its recommendation**: those rows are settled, and a design or implementation session does not
reopen them. The other rows wait for a measurement or are the coordinator's.

| # | Tension | Proposed resolution | Who decides |
|---|---|---|---|
| T1 | **D6 «out of stock → stock 0» against a seller who may publish but may not send stock** (no company status). Nothing can write 0, so a sold-out listing stays orderable. The only other tool is leaving the file, which archives and — on return — may cost a new placement (M6), against D9 | An account setting shown only without stock access: keep the listing (default, D6's letter, no spending) or withdraw it and bring it back. The default is confirmed once M6 shows what a return costs | **Settled by the owner, 30.11.2026 (Q1): as proposed** |
| T2 | **D1 «switched off with a clear reason».** Autoload refusals carry no cause; tariff and subscription remain unreadable. The measured empty stock responses leave access unknown | Read per-part state and show Avito's own sentence with usual causes worded as such. Stock uses `unknown` and the merchant switch (§6) | Coordinator (wording); M1 still needs a positive quantity response and any detectable stock refusal |
| T3 | **D9 «the plugin does not spend money» against what publication itself costs**: a view or placement tariff charges for a published listing, a package runs out, «Загрузить сейчас» ignores limits, a returned or adopted listing may be charged or lose paid options (M5, M6, M9) | The promise is defined in §12 as three things the plugin never does by itself; the tariff's own charges are said in words before the first export; auto-add is off by default | **Settled by the owner, 30.11.2026 (Q2): as proposed** |
| T4 | **D9 against the partner's P8**: he sets paid placement and paid service per category in his feed, and free «field = value» pairs could carry any paid tag | 1.0 refuses paid tags everywhere, with a sentence pointing to the cabinet. A paid-options section would be its own decision later | **Settled by the owner, 30.11.2026 (Q3): as proposed** |
| T5 | **D3 (final: own-delivery orders are view-only) against the only practising seller we have**, whose orders are mostly own delivery with CDEK waybills typed by hand — and against R6, now that WF9, WD1 and WF10 are released and make the tracking-number flow one plugin card | Card AP12 adds `dbs` in two levels (§13.6): the tracking number, and «Оформить доставку» as far as M17 shows the order gives a carrier enough; own courier and self-pickup stay later | **Settled by the owner, 30.11.2026 (Q4):** `dbs` is in 1.0; D3 stands for own courier and self-pickup |
| T6 | **D1 and D10 («no promotion, no chats») against P11**, the discount mailing the partner calls the most wanted feature. It sends messages, spends balance, and its API is neither researched nor stable | Not in 1.0. A research card after the release decides whether it becomes 1.1 | **Settled by the owner, 30.11.2026 (Q5): as proposed** |
| T7 | **Several accounts.** A bot's note on #1986 left them out of v1; no owner decision does; the module offers them; the partner needs a prefix per account | Left on as the module offers them: per account a file, a prefix, an order poll; one account per cabinet. Tested on fixtures and by the partner, since the owner has one profile | **Settled by the owner, 30.11.2026 (Q6): as proposed** |
| T8 | **D6 «unpublished → archived» against a mass accident** (an import tool drafts the catalogue). D6 itself protects against a half-built file; the research proposed a hold, the draft dropped it as an invented safeguard | Hold a file that loses more than half of its listings (and at least 20) until the merchant confirms | **Settled by the owner, 30.11.2026 (Q7): as proposed** |
| T9 | **The licence gate (R5) against the file.** Serving it is what keeps listings alive; refusing it may archive them (M7); a frozen file ignores later sales and price changes | Serve the last file, frozen, with a notice; no remote write | **Settled by the owner, 30.11.2026 (Q8): as proposed** |
| T10 | **D2 holds the name until Avito support answers; terms 2.7 may also reach menus and texts, 1.1 speaks of registering the application.** A release cannot happen without a name; support may stay silent | Build under placeholders; the marketplace's name lives in one descriptor value; AP10 gates the release only | support letter; **Settled by the owner, 30.11.2026 (Q9):** a neutral name if support stays silent |
| T11 | **D7 «by API and in the file» against C7**: a load may bring an older price back | The price is one calculation written to both; prompt rebuild; compare after each processed upload | M11, then coordinator |
| T12 | **D5 «automatically by `Id`» needs the autoload id lookup**, so it needs the subscription | Without publication access only manual linking; stated at the screen | — (a fact, stated) |
| T13 | **Stock and price to a linked listing before it is under management.** The research plan held them back; the module sends them when «sync on link» is on; a seller without the subscription never adopts | The module's switches decide; the linking confirmation names the effect | coordinator |
| T14 | **D3 leaves some orders view-only, yet their deadlines cancel them**; if a courier order needs `cncSetDetails` (M14) it joins 1.0 | Shown with deadlines and «в кабинете Авито» | M14, coordinator; `dbs` has its own actions (Q4) |
| T15 | **Unlinking, deleting an account, deactivating the plugin or a site outage end the file's hold on listings** — absence archives them, a dead address does something unmeasured | Confirmations say what will happen; the deletion preview asks to remove the link first; merchant docs; M7 | M7, then coordinator; owner is told the result |
| T16 | **D4 «checked on 2–3 categories» against thousands of leaf categories offered** | Offer the goods sections, name what was checked | — |
| T17 | **R1 «non-domain logic in the framework» against building a file model for one consumer** | In the framework, kept to what §5 names | coordinator |
| T18 | **D13 «confirm the scope after the measurement» against the measurement needing paid access** the owner's profile lacks (autoload 403, orders 403 — MEASURED), and a real order needing support's permission | Three sources in order: the partner's cabinet read-only, the owner's paid month, one permitted order; what stays unproven is §20.4 | **Settled by the owner, 30.11.2026 (Q10, Q11, Q13): as proposed** |

### 20.4 Residual risks if phase 0 leaves them open

| # | Unproven | What the design does | Merchant told |
|---|---|---|---|
| RR1 | Order actions, courier ranges and deadlines on a real order | Built from the specification with fixtures; a refusal shows Avito's words; the cabinet remains the way | release notes, docs |
| RR2 | Labels | The same | the same |
| RR3 | Marking before confirmation | The same | the same |
| RR4 | The stock formula against real reservations | One adapter value; reconcile shows drift | — |
| RR5 | Behaviour of absence, outages and two feeds beyond what M6–M8 show | Closed items, the hold, warnings, the atomic file | docs |
| RR6 | Access detection on a profile that differs from the measured owner profile | Parts fall back to `unknown` with the requirement in words; a refusal never pauses the account | docs |
| RR7 | Categories outside the checked ones | Fields and rules come from Avito's directory; «Дополнительные поля» covers a gap | category screen, docs |

## 21. Implementation card list

The owner's answers of 30.11.2026 are folded in. S / M / L are provisional relative sizes pending S0. Model tiers follow
the project rule (Haiku 5.5 for bounded work with a detailed brief, Sonnet 5.5 for routine work against this plan,
Fable 5.2 for the hardest correctness work and for the specification, one at a time); every card gets a critic of
another lineage. Every framework card carries the delivery-untouched invariant. Every card that touches a cabinet
carries the rules of §3.2. D12's sequencing gate was met with
[Wildberries Seller 1.0.0 on 08.12.2026](https://github.com/kalbac/woocommerce-wildberries-seller/releases/tag/v1.0.0).

### Phase 0

| Id | Size · tier | Depends on | Scope · acceptance |
|---|---|---|---|
| M0a — Read-only probe | S | — | **Done** (28.11.2026, #2080) |
| M0p — The partner's cabinet, read-only ([#2089](https://github.com/kalbac/woodev-plugin-framework/issues/2089)) | S · Sonnet 5.5 | written consent and keys outside the repository; access declined (§3.3) | §3.3 items marked M0p. Accept: only the methods the brief lists; no write in the request log; no seller data in any file |
| M0b — File, stock, price on the owner's profile ([#2090](https://github.com/kalbac/woodev-plugin-framework/issues/2090)) | M · Sonnet 5.5 | paid access (approved, Q10); a public HTTPS address | Partial (§3.3). Accept: every write listed before it was sent; money reported; the profile restored; test ads closed |
| M0c — One order ([#2091](https://github.com/kalbac/woodev-plugin-framework/issues/2091)) | S · Sonnet 5.5 | M0b; Avito support's permission and separate owner permission (Q13) | M13–M15, M17, or the items declared open |
| S0 — Amend this spec, confirm the scope ([#2092](https://github.com/kalbac/woodev-plugin-framework/issues/2092)) | S · Fable 5.2 | M0p, M0b, (M0c); the owner's answers | Partial (§3.3). Accept: measurements folded in; limits and deadlines fixed; **the 1.0 scope confirmed (D13)**; cards re-estimated |

### S0 implementation gates

This is the AF1 and AP1 implementation baseline established by [PR #2320](https://github.com/kalbac/woodev-plugin-framework/pull/2320).
The December 28 reassessment below records progress against it.

**AF1 — generic file publication is ready to implement within its existing acceptance.**
[#2093](https://github.com/kalbac/woodev-plugin-framework/issues/2093) points to S0 specifically for M3.
The [scheduled trial](../research/2026-11-26-avito/measurement.md#scheduled-url-trial-and-publication-15122026)
establishes that Avito can ingest a whole document from one static HTTPS URL. AF1 can implement stored export items,
streamed assembly to a temporary file, atomic replacement and the per-account address with a fake marketplace.
Verify that an interrupted build serves the previous file, that 10,000 products fit the memory limit and that an
API-push adapter gets no table write, route or job. The 10,000-product check is local AF1 acceptance. Avito's
large-report behavior is M4.

The Avito adapter's choice of a PHP/REST address requires M3 proof that Avito fetches and ingests the exact route
format shipped, including its query string or `.xml` path if used. Claims about fetch timing, user agent and
compression need request logs. The static HTTPS delivery choice has evidence already. AP4's automated
registration and schedule edits require the separate profile-write part of M3: preserve another feed, the schedule
and rate, report email and billing flag on readback and rollback, and establish the applicable link limit and
`agreement` behavior before sending writes. Immediate upload belongs to M5. Report settlement, omission and
reactivation, broken URLs, duplicate IDs across feeds and adoption (M4, M6–M9) gate the corresponding Avito
behavior and acceptance. They do not gate AF1's local build and serving contract.

**AP1 — the bounded skeleton and access handling
are ready to implement.** The S0 evidence AP1 needs is the access contract in §6, within the owner's D1/Q12
starting scope. AF6 is already delivered
([PR #2151](https://github.com/kalbac/woodev-plugin-framework/pull/2151)).

- Implement the §16 skeleton, token cache, one renewal on a 401, the account health check, and AF6 part states.
  Use a fixture for explicitly rejected credentials because the live probe exercised valid keys. Start with an
  empty cache and cover changed keys with a previously cached token.
  [Credential test reference](../gotchas/a-cached-token-makes-an-invalid-credential-test-pass.md)
  Keep transport and service failures distinct from rejection. Verify that credentials and tokens never appear
  in logs or reports, including on failure.
- Use the measured manual-mode profile 403 and report 401 alongside the account 200, and the post-save profile
  and history 200, as access fixtures. When renewal leaves the account check healthy but autoload still returns
  401, show a publication-part refusal in plain words and keep other parts running. Use Avito's message without
  inferring the subscription or tariff. A current-report 404 after a healthy profile and history read is a
  missing report case.
- Use the measured order-list 403 for the orders refusal and explain Avito's stated business-delivery
  requirement. Positive order access and live order flow stay with M1 and M13–M15/M17. Preserve `unknown` and the
  merchant switch for stock with no listing or an empty read. M1/M10 still need positive quantity and write
  evidence. The list read verifies listing access, while the single M11 write trial leaves general price-write
  access unverified. AP1 needs no write probes for these states.

Partner-profile coverage remains blocked under M0p. Category dependencies (M2), delivery route and profile
writes (M3), reports and other feed behavior (M4–M9/M12), stock/price synchronization (M10–M11), order flow
(M13–M15/M17), and write/token quotas (M16) remain with their respective cards or S0 decisions. They supply no
additional prerequisite for AP1's skeleton, refusal handling or secret-redaction tests.

### S0 reassessment against the 1.0.0 candidate

The 28.12.2026 offline evidence refers to Avito 1.0.0 at `a693dc7c7289aacb3f4d886c540e5f85e6fdf308`, built with
[Framework 2.1.71](https://github.com/kalbac/woodev-plugin-framework/releases/tag/v2.1.71). The private ZIP's
SHA-256 is `76d82cbd5538c557c809c97bb7b5397438322e17400beefda5376bc8f8b179e4`. The exact head passed
local and hosted AP1 with CPT and HPOS. The Plugins item 52 acceptance record reports independent review and 8/8 AP11
coexistence cells on the exact ZIP, plus browser checks of `Delivery` on account, product and variation and
hidden AP12 actions. These checks cover implementation and candidate behavior in the test environment.

| Cards | Reassessment and remaining acceptance |
|---|---|
| AF1, AP1 | AF1 is delivered ([#2093](https://github.com/kalbac/woodev-plugin-framework/issues/2093)). AP1 has exact-head offline evidence for access handling and refusal paths. The 10,000-offer candidate check belongs to AP11. |
| AF7, AP2–AP3 | AF7 is delivered on the sampled owner-directory evidence ([#2103](https://github.com/kalbac/woodev-plugin-framework/issues/2103)); M0p is still blocked. The candidate covers `Delivery` editing and export admission offline. Variation gallery and partner publication remain acceptance work. |
| AP4–AP5 | The candidate exercises local catalogue staging, rebuild, serving and report fixtures. M3 needs a scheduled fetch of the exact shipped address with report and row correlation. Profile writes need the preserving round trip in M3; immediate upload needs M5 and run-specific approval. M4 needs exact report-to-generation attribution. M6 needs Avito closure and reactivation proof using [the exact published closure contract](../wiki/marketplace-admin.md#confirming-a-published-closure-2388). Broken and overlapping feeds remain M7 and M8. |
| AP6–AP7 | Local fixture controls cover listing identity and stock prerequisites. Live linking and adoption need designated listings and M9 evidence. M1/M10 need an eligible active listing with known finite unreserved stock and the several-units switch, then independent readback and rollback for a write. Automatic price reconciliation needs the M4/M11 correlation in §3.3. |
| AP8–AP9, AP12 | The prior order-list 403 supplied refusal evidence. Ordinary cancellation remains disabled. AP12 offline replay exercises cancellation handling; enablement needs authorized positive `dbs` access, definitive refusal classification and terminal readback, with M13–M15/M17 covering real order behavior, deadlines, labels, marking and own-delivery tracking as applicable. [Cancellation contract](../wiki/marketplace-admin.md#reasonless-cancellation-receipts-2397) |
| AP11 | The recorded coexistence matrix and scoped browser checks passed. Plugins still owns the lower WordPress/WooCommerce/PHP matrix, variation gallery, 10,000 offers, the partner's own-product trial, and live acceptance of the integrations enabled for release. |

**S0 decision still due.** The [owner's 30.11.2026 answer](https://github.com/kalbac/woodev-plugin-framework/issues/1986#issuecomment-7264050586)
approved the planned Q12 scope and wave sequence. D13 expressly calls for final confirmation after measurement.
Record an explicit decision in #2092 on the 1.0 scope and which remaining evidence is required for it. M0p still
needs a suitable profile with written read-only consent. M0b retains the restore and measurement work in #2090.
M0c can stay open under Q13 with the affected cases recorded under §20.4. The table above reassesses current
acceptance work. The original estimates below remain provisional until the owner settles the remaining scope.

### Framework (`woodev-plugin-framework`)

«Files» are under `woodev/marketplace/`; each card may also touch its tests, `woodev/class-map.php` and, for screens,
`src/marketplace-admin/**` with its built bundle.

| Id | Size · tier | Depends on | Files | Scope · acceptance |
|---|---|---|---|---|
| AF1 — File publication ([#2093](https://github.com/kalbac/woodev-plugin-framework/issues/2093)) | L · Fable 5.2 | S0 (M3 static delivery, see gates above) | new `feed/**`, `data/**`, `jobs/**`, `class-flow-wiring.php` | §5.2, §5.6–5.7. Accept: a fake marketplace exports into a file at an address; an interrupted build serves the old one; 10 000 items; an API-push marketplace gets no table write, route or job |
| AF2a — Leaving and returning | L · Sonnet 5.5 | AF1 | `feed/**`, `flows/**`, `sync/**` (removal events) | §5.4–5.5, §5.8. Accept: the table of §5.4, category exclusion included, on the product events of both order storages; the emptied file carries closed items; return after trash and draft; **clean-up, then a later hand activation** — after a closure report and the clean-up, after an unlink and after a permanent deletion the tombstone still names the listing |
| AF2b — Fresh content and price | M · Sonnet 5.5 | AF1 | `feed/**`, `flows/**`, `sync/class-price-intents.php` | §5.3. Accept: each source of change rebuilds the item once; a failed rebuild keeps the last good item and shows the reason; the price column follows a price change and assembly loads no product |
| AF2c — New products by themselves | S · Sonnet 5.5 | AF2a | `feed/**`, `settings/**` | §5.3. Accept: off — nothing is exported by itself; on — a newly published product of a mapped category is exported once; an excluded category refuses the export, takes its stored items out and returns them when it is included again |
| AF2d — Late reports | S · Haiku 5.5 | — | `flows/**`, `jobs/**` | §10. Accept: a result that arrives after the task's deadline moves the link to its real state; a task still open is unchanged |
| AF2e — Hold of a shrunk file | S · Sonnet 5.5 | AF2a | `feed/**` | §5.4. Accept: `removed = previous_count − next_count`; held iff `removed > previous_count / 2` AND `removed ≥ 20`, the counts being the listings of the served file and of the new one. Examples: **100 → 10 held** (90 removed), **40 → 19 held** (21), **40 → 20 not held** (20 is not more than half), **19 → 0 not held** (19 is under 20). A held build leaves the previous file served; the click releases it; both numbers filterable |
| AF3 — Page of the file | M · Sonnet 5.5 | AF1, AF2a, AF2e | new `admin/pages/feed/**`, `class-marketplace-plugin.php` | §17. Accept: no page without the interface; a read makes no remote call; the «Заказы доставки» counterpart named and matched |
| AF4 — Import poll cadence | S · Haiku 5.5 | — | `flows/`, `jobs/class-poll-task-runner.php` | §10. Accept: a slow fake polls by its cadence and is woken by «results arrived»; others unchanged |
| AF5 — No warehouses; unmanaged stock | M · Sonnet 5.5 | — | `capabilities/**`, `sync/**`, `stock/**`, `diagnostics/**`, `flows/class-card-created-seeder.php`, `settings/**`, `admin/**` | §8. Accept: stock reaches the fake pusher with `0`, read-back and reconcile work, no warehouse control, reason or word; an unmanaged in-stock product sends the declared number; Ozon warehouse tests unchanged |
| AF6 — Parts per account | M · Sonnet 5.5 | — | `account/**`, `jobs/**` (gate), `diagnostics/**`, `admin/**`, `settings/**` | §6. Accept: each part refused skips its jobs and shows both sentences; `unknown` shows the requirement and the switch; an adapter without the interface unchanged |
| AF7 — Conditional fields | M · Sonnet 5.5 | M0p (M2) | `catalog/**`, `admin/pages/mappings/**` | §7.1. Accept: and/or rules in the form, the validator and the builder input |
| AF8 — Account defaults, per-product values | M · Sonnet 5.5 | AF7 | `settings/**`, `admin/product/**`, `flows/class-link-context-resolver.php`, `data/**` | §7.2. Accept: the four-level precedence; text, choice, several choices; variations follow the parent |
| AF9 — Take-over sentence | S · Haiku 5.5 | AF1 | `flows/**`, `admin/product/**`, `admin/pages/products/**` | §11.2. Accept: sentence or refusal in tab, row and bulk; none without the interface |
| AF10 — Choices of one order; deadline | S · Sonnet 5.5 | — | `admin/order/**`, `admin/pages/orders/**` | §13.3. Accept: choices differ per order, no remote call on open; the deadline only for an adapter that reports it |
| AF11 — The listing noun | M · Sonnet 5.5 | AF3, AF5 (shared strings) | strings in `admin/**`, `settings/**`, `diagnostics/**`, `deletion/**` | §15. Accept: a fake with its own noun and `NO_WAREHOUSES` shows no «карточка» or «склад»; defaults unchanged |
| AF12 — Assembled texts | M · Sonnet 5.5 | AF8 (settings fields) | `catalog/**` (source), `flows/**`, `settings/**` | §7.3. Accept: the rules of §7.3 on a simple product and on a variation; hidden tags; both filters; other sources unchanged |
| AF13 — Match by WooCommerce id | S · Sonnet 5.5 | — | `flows/class-match-key.php`, `flows/class-unit-matcher.php`, `flows/class-unit-product-source.php` | §11.1. Accept: with product 42 (SKU `BLUE`) and product 17 (SKU `42`) the id key `42` links product 42, the SKU key `42` links product 17, and neither kind is tried for the other; a variation id links the variation; an id of no product links nothing; adapters without the key unchanged |

<a name="plugin-working-repository-woocommerce-listings-seller"></a>

### Plugin (working repository [`woocommerce-avito-seller`](https://github.com/kalbac/woocommerce-avito-seller))

| Id | Size · tier | Depends on | Scope · acceptance |
|---|---|---|---|
| AP1 — Skeleton, connection, parts (plugin #1) | M · Sonnet 5.5 | S0 (access contract, see gates above), AF6 (delivered) | §16, §6. Accept: wrong keys; each refused part in plain words from the measured pairs; a 401 on autoload pauses nothing; no token in a log or report |
| AP2 — Categories, mappings, values, validation | L · Sonnet 5.5 | AP1, AF7, AF8 | §7.1–7.2, §7.5–7.6, §5.1. Accept: checked categories end to end; `Id` source and prefix; «Дополнительные поля»; no paid field can be saved |
| AP3 — Items, texts, photos, document | L · Sonnet 5.5 | AP2, AF1, AF2b, AF2c, AF12 | §5, §7.3–7.5. Accept: golden documents incl. a variable product with grouping; a live load of the test ads; conversion and stable URLs; the variation gallery read from WooCommerce's own key; auto-add and a category exclusion on the rig |
| AP4 — Profile, schedule, upload | M · Sonnet 5.5 | AP3, AF3 | §12. Accept: a foreign link and schedule survive every operation; the confirmations; the first-export sentence |
| AP5 — Load report and states | M · Sonnet 5.5 | AP3, AF2d, AF4 | §10. Accept: late, partial and replaced reports from fixtures; messages at the product |
| AP6 — Existing listings, reconciliation | M · Sonnet 5.5 | AP5, AF2a, AF9, AF13 | §11. Accept: the SKU, prefix + SKU and prefix + product-id shapes — the colliding numeric SKU included — and manual link on the rig; adoption of a hand-published test ad without a duplicate; the reconciliation list and its action, also for a listing activated by hand after its item was cleaned up |
| AP7 — Stock and prices | M · Sonnet 5.5 | AP5, AF5, AF2b | §8–9. Accept: live write and read-back; wait before the number; formula per M10; the out-of-stock choice (Q1) |
| AP8 — Delivery orders | L · Sonnet 5.5 | AP6, AP7, AF10 | §13.1–13.3 (the `dbs` actions are AP12's). Accept: both order storages, every scheme, actions, deadlines; fixtures and, if permitted, one order |
| AP9 — Labels and marking | M · Sonnet 5.5 | AP8 | §13.4–13.5. Accept: pickup-point only; codes before confirm; withdrawal |
| AP10 — Name, identifiers, artwork | S · coordinator + Codex for images | support answer, or the neutral name of Q9 | §2, T10. Accept: every identifier and text renamed to the final ones before any release |
| AP11 — Acceptance and release materials | M · Haiku 5.5 | all | §19.3, §20.4; the partner's run; merchant docs for a WordPress novice (what a private person gets; «дубль» refusals; what publication costs); the release package |
| AP12 — Own-delivery orders (`dbs`) | M · Sonnet 5.5 | AP8; M17 for level 2 | §13.6. Accept, level 1: a `dbs` order in `on_confirmation` shows «Подтвердить» and «Отменить» with its `confirmTill` deadline, and both reach Avito (fixtures); recipient, phone and the pickup point's text written and kept (WF9's rules); «Указать трек-номер» by row and from the order, both refusals shown; `rdbs` and `cnc` still view-only. Level 2 only as far as M17 allows: the wizard opens for a `dbs` order, the manager chooses the point, the shipment's number reaches Avito once. The report states which of the three assumptions of §13.6 were proven |

### Order and parallelism

The partner's requirements are almost all about the file, so the file comes first.

| Wave | Cards | The merchant gets |
|---|---|---|
| 0 | M0p, M0b, (M0c), S0 | — |
| 1 — publication | AF1, AF2a–AF2e, AF3, AF4, AF6, AF7, AF8, AF9, AF12, AF13 → AP1–AP6 | connection, categories, texts, the file, load report, existing listings; prices in the file |
| 2 — stock and price | AF5, AF11 → AP7 | stock and prices by API |
| 3 — orders | AF10 → AP8, AP9, AP12 | orders, courier time, labels, marking, own-delivery orders with a tracking number |
| 4 | AP10, AP11 | the release |

```text
M0p ─► AF7 ─► AF8 ─► AF12
(M0p, M0b, M0c) ─► S0 ─► AF1 ─► AF2a ─► AF2c, AF2e        AF1 ─► AF2b, AF9
AF1, AF2a, AF2e ─► AF3
AF2d, AF4, AF5, AF6, AF10, AF13 wait for nothing
S0, AF6 ─► AP1 ─(AF7, AF8)─► AP2 ─(AF1, AF2b, AF2c, AF12)─► AP3 ─(AF3)─► AP4
                          AP3 ─(AF2d, AF4)─► AP5 ─(AF2a, AF9, AF13)─► AP6
                          AP5 ─(AF5, AF2b)─► AP7
AP6, AP7 ─(AF10)─► AP8 ─► AP9, AP12 (its level 2 after M17)
AF3, AF5 ─► AF11 ;  support answer or Q9 ─► AP10 ;  all ─► AP11
```

The AF1 and AP1 arrows take their respective contracts from S0 as described above. The full Phase 0 row still
tracks S0's scope and release decisions.

Framework cards that share files (AF5, AF6 and AF8 in `settings/**` and `admin/**`; AF8 and AF12 in `settings/**`)
are taken one after another; the AF2 slices share `feed/**` and follow the arrows above. **Owner, Q12 (30.11.2026):**
the partner gets a test build after wave 1; 1.0 is released after wave 3.

| | L | M | S | Cards |
|---|---|---|---|---|
| Phase 0 (left: M0p, M0b, M0c, S0) | — | 1 | 3 | 4 (+1 done) |
| Framework (AF1, AF2a–AF2e, AF3–AF13) | 2 | 8 | 7 | 17 |
| Plugin (AP1–AP12) | 3 | 8 | 1 | 12 |
| **Total left** | 5 | 17 | 11 | 33 |

## 22. Вопросы владельцу — решены 30.11.2026

**Владелец ответил 30.11.2026: «всё по рекомендациям» — по всем тринадцати вопросам.** Ниже каждый вопрос и принятое
решение. Решения окончательные, как D1–D13; сессия проектирования или разработки их не пересматривает.

1. **Товар закончился, а передавать остатки Авито продавцу не разрешает** (нет статуса компании или ИП). Записать
   «0» нельзя, объявление остаётся в продаже. Снять его можно только убрав из файла — тогда при поступлении товара
   объявление публикуется заново, и на части тарифов это может стоить денег.
   **Решено:** настройка в аккаунте — «оставлять объявление» (по умолчанию) или «снимать и возвращать при
   поступлении». К значению по умолчанию возвращаемся после замера, сколько стоит возврат объявления.
2. **Что именно значит «плагин не тратит деньги».** Сама публикация на тарифе с оплатой за просмотры или размещения
   стоит денег — это тариф продавца, плагин на это не влияет.
   **Решено:** плагин сам не заполняет платные поля и не заказывает услуги; публикует только то, что продавец
   выгрузил или включил; расписание и «Загрузить сейчас» — только по подтверждённому нажатию. Перед первой
   выгрузкой один раз словами говорим, что размещение оплачивается по тарифу Авито.
3. **Платное размещение и платные услуги по категориям** — партнёр настраивает их в своём фиде и просит то же;
   кроме того, в «Дополнительные поля» можно вписать любой тег.
   **Решено:** в 1.0 платные теги запрещены везде, с подсказкой «настройте в кабинете Авито». Отдельный раздел
   платных услуг — позже, отдельным решением.
4. **Заказы со своей доставкой (трек-номер).** По решению D3 они в 1.0 были только видны, но у партнёра это основной
   поток (накладные СДЭК вручную).
   **Решено:** доставка продавца с трек-номером входит в 1.0 (карточка AP12); свой курьер и самовывоз — следующим
   выпуском, как и было. Что именно входит: заказ становится обычным заказом с получателем, трек-номер передаётся на
   Авито кнопкой — это точно. Кнопка «Оформить доставку» (создать отправление в СДЭК или Яндексе и передать
   трек-номер автоматически) — **с оговоркой**: пока не проверено, что заказ Авито содержит адрес или пункт,
   пригодный для нашего плагина доставки (по документации адрес покупателя Авито отдаёт только для «своего
   курьера», а для доставки продавца — пункт выдачи службы), и что Авито принимает трек-номер отправления,
   созданного магазином. Проверяем на замере (M17). Если адреса нет — менеджер выбирает пункт в мастере сам; если
   нужно автоматическое сопоставление пунктов — это отдельная карточка после замера.
5. **Рассылка скидок** — партнёр называет её самой востребованной. Это продвижение и сообщения покупателям, она
   тратит баланс, а её API мы не изучали (по словам партнёра, оно нестабильно).
   **Решено:** не в 1.0. После выпуска — карточка-исследование API; по её итогам решаем про 1.1.
6. **Несколько аккаунтов Авито.** Модуль это умеет: у каждого аккаунта свой файл, свой префикс Id и свои заказы.
   **Решено:** оставить включённым, один аккаунт плагина на один кабинет Авито. Проверяем на заглушках и силами
   партнёра.
7. **Защита от массового снятия.** Если программа импорта переведёт весь каталог в черновики, следующая загрузка
   отправит все объявления в архив.
   **Решено:** если новый файл теряет больше половины объявлений (и не меньше 20), плагин продолжает отдавать
   прежний файл и спрашивает на странице «Автозагрузка»: «Снять N объявлений?» — одно нажатие подтверждает.
8. **Лицензия закончилась.** Файл — это то, что держит объявления на Авито.
   **Решено:** продолжать отдавать последний собранный файл без обновлений и показывать уведомление; новых запросов
   к Авито не делать. Объявления покупателя из-за лицензии не снимаем.
9. **Название, если поддержка Авито не ответит** к готовности первой волны.
   **Решено:** выпускать под нейтральным названием без слова «Авито» в названии, слаге и иконке; «для Авито» —
   только в описании.
10. **Доступ для замера на вашем профиле.** Сейчас автозагрузка и заказы на нём закрыты (замер 28.11).
    **Решено:** оплатить один месяц (реквизиты ИП или юрлица, тариф, подписка «Расширенная», немного денег на
    кошельке) непосредственно перед замером.
11. **Кабинет партнёра для чтения.**
    **Решено:** попросить у него ключи с письменным согласием: только запросы на чтение, список методов — в
    задании; ключи хранятся в файле вне репозитория.
12. **Объём и порядок выпуска (D13).**
    **Решено:** объём 1.0 — по D1 (файл, отчёт, остатки, цены, заказы) плюс требования партнёра из таблицы §14 и
    доставка продавца с трек-номером (вопрос 4). Партнёру отдаём тестовую сборку после первой волны (файл, отчёт,
    привязка), 1.0 выпускаем после третьей.
13. **Разрешения на замер.**
    **Решено:** (а) чтение остатков (у Авито это POST-запрос, который ничего не меняет) разрешено как чтение;
    (б) проверочный заказ на своё объявление — только после ответа поддержки; если она не разрешит или не ответит,
    действия с заказами, этикетки и маркировка идут в выпуск как непроверенные на живом заказе, с пометкой в
    описании (как у Ozon и Wildberries).

## Revision log

| Date | Change |
|---|---|
| 30.11.2026 | First version: from the owner's decisions D1–D13, the research, the read-only probe of 28.11 and the design partner's requirements (#1986); framework read at `9a739379` (2.1.29). Supersedes the Sonnet draft of 28.11 |
| 30.11.2026 | **The owner's answers:** all thirteen questions of §22 by their recommendations — recorded in §22, §20.3 and decisions.md (A1–A13). Own-delivery orders with a tracking number move into 1.0 (Q4, amending D3): AP12 is no longer conditional, new §13.6. **Critic review of PR #2086** (no owner decision changed): (1) matching an old `Id` built from the WooCommerce id is not delivered by WF3 — new card AF13, the collision case in AF13 and AP6; (2) «Оформить доставку» for `dbs` rests on three unverified assumptions — two levels in §13.6, new measurement item M17; (3) reconciliation gets a tombstone that survives the clean-up, an unlink and a deletion — §5.5, §11.3, §18; (4) category exclusion applies to items already in the file — §5.3–5.4; (5) AF2 split into AF2a–AF2e, dependencies re-pointed; (6) the probe's account state is stated as unknown — §0, §2, §3.1. Cards: 17 framework, 12 plugin, 4 phase-0 left |
| 30.11.2026 | Second critic round of PR #2086 (no owner decision changed): the hold of AF2e is one stated calculation with four examples — §5.4, §15, §21; confirmation and cancellation of a `dbs` order are the plugin's and belong to AP12 — §13.3, §13.6; the card graph draws M0p → S0 and S0 → AP1 |
| 15.12.2026 | Partial S0 records owner-profile access, format validation, scheduled import, price rollback, tariff and cleanup observations. §21 records the AF1 and AP1 implementation gates. D13 confirmation and re-estimates remain open |
| 28.12.2026 | S0 adds the later sampled measurements and reassesses card acceptance against the offline 1.0.0 candidate. Final D13 confirmation, M0p and M0b remain open; the optional M0c still requires Q13 permission |

## Related

- [Owner decisions](../research/2026-11-26-avito/decisions.md) — D1–D13, final
- [Research index](../research/2026-11-26-avito/README.md) — API map, gap map, access list
- [Owner-profile measurements](../research/2026-11-26-avito/measurement.md) — the baseline probe and the December trials
- [Input pack for the specification](../research/2026-11-26-avito/spec-input.md) — the gap map against the framework
- [Sonnet draft](../research/2026-11-26-avito/spec-draft.md) — input, superseded by this file
- [Wildberries Seller 1.0 plugin design](2026-11-26-wildberries-seller-plugin-design.md) — the shape followed and the extensions reused
- [Marketplace module design](../wiki/marketplace-admin.md) — the module this plugin is built on
- [ADR-013](../adr/013-marketplace-layer-and-react-admin-in-the-framework.md) — the marketplace layer in the framework
- [ADR-005](../adr/005-platform-v2-clean-break-policy.md) — installed-site data contracts
