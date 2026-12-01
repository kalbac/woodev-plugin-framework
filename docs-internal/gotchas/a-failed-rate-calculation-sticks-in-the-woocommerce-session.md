# gotcha: A failed rate calculation sticks in the WooCommerce session

**Namespace:** `[woocommerce/shipping]`
**Discovered:** 01.12.2026, support ticket 17273 reproduced on a stand (#2121)

## What happens

A carrier request throws during a recalculation, the framework adds no rate, and WooCommerce stores that shortened
list in `shipping_for_package_{n}` under an unchanged package hash. The carrier is never asked again. From WooCommerce
11.2.2 the buyer's posted rate is also refused as unlisted (`ShippingUtil::is_shipping_rate_listed()`), the choice
moves to another rate, and a payment method limited to the lost one disappears: «Invalid payment method» on every
retry, after the carrier has recovered too. With an unrestricted payment method the order is placed with the OTHER
delivery.

## ❌ Wrong

- Clearing the session key inside the failure action: WooCommerce writes the list AFTER the methods have answered, so
  it comes straight back.
- A «failure mark» in the package hash: a submit calculates shipping more than once, so a carrier that is down is asked
  again within the same request and the list can differ halfway through.
- Finding the keys with `WC()->session->get_session_data()`: it re-reads STORAGE, so a list first calculated in this
  request is not there.
- Cancelling the eviction because a later calculation's package looks different: WooCommerce 11+ leaves fields
  (`package_name`, `total`, …, filterable) out of the rate cache hash and serves the same failed list. Compare the
  stored `package_hash` instead.
- Keeping the lost choice as a set of rate ids: two packages may choose the same rate, and the surviving one hides the
  loss.
- Refusing the block order on `woocommerce_store_api_checkout_update_order_from_request`: WooCommerce resolves the
  payment method first and answers its own 400 when the lost delivery was the only one that method is limited to.
- Refusing the lost delivery only once: WooCommerce keeps the substitute selected, so the next unchanged click
  places it (#2126). On the classic checkout the refusal also follows core's «Invalid payment method», added in
  `validate_checkout()` before `woocommerce_after_checkout_validation`.
- Only restoring the chosen rate: core drops a choice that is not offered, so nothing protects the order while the
  carrier stays down. And a refresh after a classic refusal posts the old radio back: it restores nothing on
  WC ≥ 11.2.2 (unlisted) and overwrites a server-side restore when it posts the substitute.
- Ending the hold on `woocommerce_cart_emptied` alone: `WC_Cart::remove_cart_item()` empties a cart without it, and
  package keys are reused. The classic cart page selects through `wc_ajax_update_shipping_method`, which neither the
  order review nor the Store API hook sees.
- Tracking the hold per package: keys are positions, so removing a parcel renumbers them and a split copies them. Three
  rounds of migrating per-package holds each opened a new hole (a copy that recreates a released hold, a pick that
  misses an unmigrated one). One hold for the whole cart — what was chosen, what the buyer was left with, the cart
  lines — has nothing to migrate.
- Judging a Store API selection against the snapshot of the last refusal: a free-shipping coupon moves the selection
  afterwards, and picking the old rate back looked unchanged. Note `chosen_shipping_methods` when the request begins
  (`rest_request_before_callbacks`); WooCommerce stores the pick before it announces it.
- Accepting a repeat after a warning («second refusal, third click passes»): the owner rejected it (#2126) — two
  notices are not a choice.
- Taking any posted rate for a pick: every refresh posts the selection, and a lone rate is a hidden input. A pick
  needs two listed rates and a value the buyer did not already have in front of them.
- Replacing the held choice when the substitute fails too: the buyer never picked the substitute, and its return
  would then select it.
- Selecting a rate server-side and answering with the Store API cart: `get_cart_for_response()` reuses totals already
  calculated, so the 409 shows the new selection with the old amounts. Recalculate first.

## ✅ Correct

`Rate_Failure_Recovery`: remember the failed package, learn its key and the choice it takes away on
`woocommerce_shipping_packages`, and `set( $key, null )` on `shutdown` before priority 20. Refuse a block order on
`woocommerce_store_api_cart_errors` (checkout `POST` only), with `woocommerce_store_api_checkout_update_order_meta`
for a calculation that fails after that validation. Remove the `payment` error in the classic hook (run it at
`PHP_INT_MIN`, while that code holds core's entry only). Hold the lost choice in the session until the buyer picks a
delivery (checkout, cart page, Store API) or the cart is emptied, and tie it to the cart item keys of the lost parcel,
following them across package keys: refuse a submit of another one, select the lost rate back when it is offered
(`reload_checkout`, not `refresh_totals`), and while it is not offered refuse every repeat. A buyer left with one rate
cannot pick it: the way on is the lost rate returning or an emptied cart, and the refusal says so. One request can
still ask a failing carrier more than once: losing a pickup choice changes the package. A carrier failure turned into
`null` fires no action and is not covered.

## Scope — one package

The hold keeps the delivery from being replaced on a repeat order **for a cart of one package**. No Woodev carrier
splits a cart, so that is every Woodev shop. A third-party package splitter (WooCommerce's Advanced Shipping Packages,
Multiple Shipping Packages) is not covered, and three gaps are known and left open — card
[#2129](https://github.com/kalbac/woodev-plugin-framework/issues/2129):

1. Recovery compares the lost choice with the packages it was made for, so a package created by a split after the
   loss goes through with its substitute once the original one recovers.
2. A pick on one package ends the hold for all of them, so another package that lost its delivery goes through with
   its substitute.
3. On the classic checkout, picking the recovered rate again is ignored after a package changed its key (another
   parcel removed), so the buyer must pick a third rate first.

The fix, if it is needed, keeps the one record and acknowledges only the package the buyer picked for.

## Related

- [woocommerce-caches-rates-per-package-hash-so-a-rate-gate-must-change-the-package](woocommerce-caches-rates-per-package-hash-so-a-rate-gate-must-change-the-package.md) — the same session cache, a gate instead of a failure
