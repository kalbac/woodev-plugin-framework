# Gotcha: [shipping/checkout] A «Place order» press right after a postcode or city edit is lost in core

**Namespace:** shipping/checkout / **Discovered:** s178, re-measured 05.12.2026 (#1279)

## What happens

On the Checkout block, the shopper edits the postcode or city and presses «Place order» straight away: nothing happens,
no message, no request. The second press works.

## Root cause

WooCommerce core, none of our code. Below 11.4 the mousedown blurs the field, core pushes the unsent address, and the
button is disabled before the mouseup, so the browser drops the click. WooCommerce 11.4 (core PR 69896, upstream issue
69892) disables the button on the keystroke instead: the first press is still ignored, but the button is visibly greyed.

Measured on a clean WooCommerce in Playground, 3 runs per cell, a 100 ms human press:

| edit | 11.3.1, no guard | 11.3.1, guard | 11.4.0-beta.1, no guard | 11.4.0-beta.1, guard |
|---|---|---|---|---|
| postcode or city | lost | placed, 1 request | greyed, ignored | greyed, ignored |
| street | placed | placed | placed | placed |

## Fix

`src/checkout-blocks/place-order-guard.ts` repeats only a press that started on an ENABLED button and ended on a
disabled one.

- ❌ repeat any press made while the button is disabled: on 11.4 that places an order past core's own block.
- ✅ require `disabled === false` at mousedown, so on 11.4 the guard never fires.

The guard stays while WooCommerce below 11.4 is supported; its removal is #2164. A browser test of this press must
accept both behaviours (`tests/e2e/coexistence/06-block-checkout.spec.js`), because the rig installs the latest
stable WooCommerce.

## Related

- [wc-store-api-batches-update-customer-300ms-after-updating-flips](wc-store-api-batches-update-customer-300ms-after-updating-flips.md) — the other timing trap of core's address push
