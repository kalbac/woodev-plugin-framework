# The order takes the shipping method from the session, not from the post

**Card:** #1825 (live shop: 2 of 66 pickup orders in a week were placed without a point).

## Root cause

`WC_Checkout::create_order()` builds the shipping lines from `WC()->session`'s
`chosen_shipping_methods`. A classic submit whose `shipping_method[0]` is absent or empty leaves the
choice from the last `update_order_review` in place, so the order is placed with it. A check that
reads only `$_POST['shipping_method']` sees `''`, decides the method needs no pickup point, and lets
the order through.

At `woocommerce_checkout_process` neither source is final: `update_session()` runs after it, takes
the posted address and recalculates. A billing-only shop whose new city offers the pickup alone, or
a posted rate WooCommerce no longer lists, ends with a rate no pre-recalculation read predicted.

## ❌ Wrong

```php
add_action( 'woocommerce_checkout_process', $check_pickup ); // the session is one step behind
$method = $_POST['shipping_method'][0] ?? '';                // '' reads as "no pickup method"
```

## ✅ Correct

```php
add_action( 'woocommerce_after_checkout_validation', $check_pickup ); // rates recalculated
$method = Checkout_Handler::placed_method_id();                       // the session's final choice
```

A swapped delivery is also refused, not accepted: `Rate_Failure_Recovery` records the selection at
`woocommerce_checkout_process`, compares it (or the posted rate) with the final one and holds the
lost choice, so repeating the click places nothing until the buyer picks (#2126). It judges only
swaps with a framework carrier's rate on one side. A buyer left with a single rate cannot pick:
they wait for the lost one (for an address change — restore the address) or empty the cart.

## Related

- [the shipping-checkout index](../gotcha-index/shipping-checkout.md)
- [a failed rate calculation sticks in the WooCommerce session](a-failed-rate-calculation-sticks-in-the-woocommerce-session.md)
