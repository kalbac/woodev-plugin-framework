# CDEK + Yandex coexistence — rig specs (spec §13 / D9)

Playwright specs for the five acceptance scenarios of the Yandex Delivery v2 design
(`docs-internal/specs/2026-10-12-yandex-v2-plugin-design.md` §13), run against the **live dev rig** — never in CI.
Card: `kalbac/woocommerce-yandex-delivery#18`. Results and defects: the Y15 report of the session that wrote them.

| Spec | Scenario |
|---|---|
| `01-carrier-switching.spec.js` | 1 — CDEK point → Yandex point → CDEK in one classic-checkout session |
| `02-failed-payment.spec.js` | 2 — failed payment, re-checkout with the other carrier on the SAME order |
| `03-orders-pages.spec.js` | 3 — each carrier's orders page shows only its own orders |
| `04-framework-versions.spec.js` | 4 — two framework versions: the newer copy runs |
| `05-deactivation.spec.js` | 5 — deactivate each plugin in turn |
| `06-block-checkout.spec.js` | 1 on the block checkout (block-only gaps are recorded, not release blockers) |
| `07-field-modes-matrix.spec.js` | framework #1179 — all 8 combinations of the «Регион» / «Населённый пункт» field modes, 12 big and small places picked from the suggestions, pickup points of both carriers, an order per cell |
| `08-order-limits.spec.js` | framework #1179 — «Минимальная/Максимальная сумма заказа» and «Минимальная/Максимальная стоимость доставки» on both plugins' method instances (hidden / offered / clamped price, the admin hint) |

`07` and `08` are the two-carrier acceptance matrix of #1179; each spec's header lists its cells, the settings read off the code and
its API budget. They share `matrix-helpers.js` (the three location widgets, the rates the buyer sees, byte-exact option restore, a
whole-rig snapshot, an outbound-request counter) and install the rig-only mu-plugin `rig/zz-1179-api-counter.php` themselves (and
remove it again): it appends one line per outbound HTTP request to `wp-content/uploads/1179-api-calls.log`, and each spec prints
`API-CALLS <spec> cdek=… yandex=…` when it ends. Run them one at a time; they never export an order to a carrier.

## Rig requirements

- dev rig on `:8973`, **both** `woocommerce-edostavka` (CDEK, `v2`) and `woocommerce-yandex-delivery` active;
- a CDEK pickup and a Yandex pickup (and courier) instance in the zone serving Russia;
- the Yandex token configured for the production contour (`WOODEV_YANDEX_PROD_TOKEN` constant) and a drop-off point in the
  pickup instance's `platform_station`;
- the rig-only helper mu-plugin: `tests/e2e/coexistence/rig/install.sh` (remove with `install.sh remove`). It adds the «Y15 flaky
  gateway» and an equal-rate switch used by scenario 2, both inert until a spec sets their options;
- the specs reach wp-cli through `docker exec` (`WOODEV_E2E_WP_CLI_CONTAINER` overrides the container name).

Range-shipping's «city mode» (`woodev_range_rate_city_mode`) may be either way: `06` and `07` find settlements by typing, so
they switch it off for their own run and put it back.

## Running

```bash
npx playwright test --config=playwright.config.js tests/e2e/coexistence          # all, ~8 min, one worker
WOODEV_E2E_STRICT=1 npx playwright test ... tests/e2e/coexistence                 # known defects run as ordinary assertions
WOODEV_E2E_CDEK_EXPORT=1 npx playwright test ... 05-deactivation.spec.js          # also ONE real CDEK export (see below)
WOODEV_E2E_CDEK_DEACTIVATE=1 npx playwright test ... 05-deactivation.spec.js      # also the two «CDEK deactivated» tests (see below)
node tests/e2e/coexistence/rig/cleanup-orders.js [--dry-run] [--keep=ID,ID]       # delete the orders the specs created
```

Run a scenario's specs with a **long shell timeout or in the background** — scenario 4 alone restarts nothing but rewrites
plugin files, and the checkout flows take 15-50 s each.

## A carrier that throttles is not a defect

The rates are live. When Yandex answers «Yandex throttled the request», the framework hides its method for that calculation, and
a spec fails with «method … is not offered» or a short list of carrier methods (seen in `01` F4 and `07` cell C, #1823). On
such a failure the run prints the latest «Rate calculation failed» log lines; if throttling is the reason, run the spec again
later. The specs do not retry by themselves: a retry would only add load.

## Known defects are annotated, not hidden

An open defect's assertion is wrapped in `expectKnownDefect( 'F7', reason, () => expect( … ) )` (`helpers.js`); every other
assertion of the test is ordinary and fails the test normally. While the wrapped assertion fails, the failure is recorded as a
`known-defect` annotation and the test passes; the day it PASSES, the wrapper throws «F7 is FIXED» and the test turns red — the
cue to unwrap it and keep the check as an ordinary `expect`. A defect with several facets gets one wrapper per facet, so fixing
one cannot hide behind another that still fails. Anything that is not an assertion failure (a timeout, a crashed page) is
rethrown, never read as «still broken». The check inside a wrapper must use hard `expect`, not `expect.soft`.
`WOODEV_E2E_STRICT=1` runs the wrapped assertions as ordinary ones so the real messages show.

Currently wrapped: F7 (`05-deactivation.spec.js`, CDEK deactivated → Yandex methods vanish). The #1179 matrix (`07`, `08`) has no
wrapped defect left.

Fixed defects (their assertions are ordinary now):

- F2 — choosing a pickup point moved the chosen method to Free shipping — fixed in framework #1268
- F3 — the CDEK order kept the Yandex pickup point's meta — fixed in framework #1267
- F4 — the Yandex guard refused the whole order on a stale CDEK point — fixed in the Yandex plugin #53
- F5 — switching back did not restore the CDEK point's address — fixed in framework #1264
- F6 — a reused order kept the meta of the carrier the buyer left — fixed in framework #1267
- B1 — the block checkout did not restore the remembered CDEK point after a Yandex point was chosen — fixed in framework #1263
- M1 — CDEK hid a method (no route, order-amount limit) without a line in the admin «method hidden» hint — fixed in the CDEK plugin #104
- M2 — confirming a Yandex pickup point blanked a text-with-suggestions «Населённый пункт» — fixed in framework #1292 and the Yandex plugin #94
- M3 — with «Регион» removed the Yandex courier rate was gone for every settlement outside its own region (geocoded «Russia, *, Приозерск») — fixed in the Yandex plugin #100 (rates) and #102 (export): the courier region now comes from the settlement record, never `*`

## What the specs change on the rig, and put back

Every spec restores what it changed in `afterAll`: the Yandex courier instance's `is_enabled` flag (the scenarios switch it off or on; restored to what it was), the helper options (`y15_flaky_gateway`, `y15_equal_rates`), plugin activation (scenarios 4 and 5),
and — scenario 4 — a throw-away old-framework copy of the Yandex plugin in the container plus the `WOODEV_FRAMEWORK_DIR` line of
`wp-config.php` (restored byte for byte). A crashed run is recovered by hand with
`wp plugin activate woocommerce-edostavka woocommerce-yandex-delivery`, `rm -rf wp-content/plugins/0-y15-yandex-oldfw`, and
copying `wp-config.php.y15-scenario4` back over `wp-config.php` if it still exists.

The specs never delete their orders (a failure can be inspected). Every order a spec creates is appended to a ledger
(`helpers.js` → `ORDER_LEDGER`, default `$TMPDIR/woodev-y15-coexistence-orders.txt`, override with `WOODEV_E2E_ORDER_LEDGER`);
`rig/cleanup-orders.js` deletes exactly the ids in the ledger — never an e-mail or other pattern match — and spares the ones marked
`keep:` (the order exported to CDEK for real) and any `--keep=` ids.

`06` and `07` switch range-shipping's city mode off and put it back.

`07` and `08` also change, and put back in `afterAll` (a failed cell included): the two field-mode options and `region_field` (`07`), the two
plugins' «Логирование» flags (`08`), the raw settings of any method instance a cell patches (restored byte for byte), and the admin
user's saved address / locality / persistent cart (the hint cells log in as admin). Each spec snapshots the whole rig before and
compares it after (`matrix-helpers.js` → `rigSnapshot()`; transients, sessions, cron, the updater caches and WooCommerce's own
`wc_pending_batch_processes` queue are not part of it, nor are the runtime counters listed in `snapshot-noise.js` — a new
self-moving option goes there) and fails its `afterAll` on any difference. The orders they place are in the
ledger, so `cleanup-orders.js` removes them.

## Deactivating CDEK is opt-in

CDEK's deactivation removes its remote webhook subscription from the CDEK account, and reactivation does not restore it. So the
two scenario-5 tests that deactivate CDEK (survival of CDEK's data + Yandex orders page, and F7) run only with
`WOODEV_E2E_CDEK_DEACTIVATE=1`; by default they are skipped and a plain run leaves the CDEK account untouched. After an opt-in
run, re-save CDEK's webhook settings (or re-register the subscription) before relying on CDEK webhooks on that rig.

## The real CDEK export

The CDEK production account is a test account: a few calculations and ONE real export are agreed, a courier call never. The
export runs only with `WOODEV_E2E_CDEK_EXPORT=1`, in scenario 5 (Yandex deactivated), on the order that run places. A Yandex
export is not possible — its production billing is inactive, so `offers/confirm` and `request/*` are never sent; scenario 3
«exports» a Yandex order by writing `_yandex_delivery_request_id` and `_yandex_delivery_state_status` directly.
