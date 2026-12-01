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

## ✅ Correct

`Rate_Failure_Recovery`: remember the failed package, learn its key on `woocommerce_shipping_packages`, and
`set( $key, null )` on `shutdown` before priority 20. A carrier failure turned into `null` fires no action and is not
covered.

## Related

- [woocommerce-caches-rates-per-package-hash-so-a-rate-gate-must-change-the-package](woocommerce-caches-rates-per-package-hash-so-a-rate-gate-must-change-the-package.md) — the same session cache, a gate instead of a failure
