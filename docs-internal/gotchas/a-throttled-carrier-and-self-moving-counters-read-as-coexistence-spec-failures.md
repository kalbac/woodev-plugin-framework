# Gotcha: [rig/acceptance] — a throttled carrier and self-moving counters read as coexistence-spec failures
> Tags: rig, acceptance, e2e, yandex | Card: #1823 (05.12.2026)

## What happens

The coexistence specs (`tests/e2e/coexistence/`) fail although the code under test is fine, in two ways:

- a spec reports «method `yandex_delivery_pickup` is not offered» or a short list of carrier methods (`01` F4, `07` cell C);
- `07` / `08` pass every check and fail `afterAll` «the rig differs from its snapshot».

## Root cause

- The rates are live. The rig's WooCommerce log showed «Yandex throttled the request»
  (`Woodev_API_Rate_Limit_Exception`) at the time of both failures: the framework hid the method. A run minutes later passed.
- Plugins and the framework keep runtime counters, caches and poll stamps in `wp_options`; they move during any run.

## Fix

❌ Reading the first red run as a regression, retrying inside the spec (more load on a throttling carrier), or ignoring every
`woodev_*` option in the snapshot (hides real settings).

✅ Read the «Rate calculation failed» line the spec now prints (check its time) and run the spec again later. A new
self-moving option goes into `tests/e2e/coexistence/snapshot-noise.js` by name, and into its Jest test.

Related trap in the same helpers: «no `.blockOverlay`» looked up once, then a fixed sleep, can pass before WooCommerce's timed
`update_checkout` has drawn the overlay. `settle()` now needs an unbroken quiet beat (`checkout-quiet.js`). This is the likely
cause of the single `01` F5 failure; it was not reproduced.

## Related

- [the-licence-updater-cache-options-change-by-themselves-during-a-rig-run](the-licence-updater-cache-options-change-by-themselves-during-a-rig-run.md)
- [a-rig-measurement-on-a-timer-invents-a-defect-that-is-not-there](a-rig-measurement-on-a-timer-invents-a-defect-that-is-not-there.md)
- [coexistence specs README](../../tests/e2e/coexistence/README.md)
