# The order takes the shipping method from the session, not from the post

**Cards:** #1825 (live shop: 2 of 66 pickup orders in a week were placed without a point), #2147 (gateway
coordination).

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
lost choice. It judges only swaps with a framework carrier's rate on one side.

## Code that also runs outside a submit

`woocommerce_available_payment_gateways` fires on a page render, on `update_order_review`, on the
pay-for-order screen and during the submit. Only the submit may read the session:
`Checkout_Handler` does so once `woocommerce_checkout_process` has **finished**
(`did_action() && ! doing_action()`) — while it runs, `update_session()` has not taken the post yet.
WooCommerce's own submit evaluations (validation, order creation, payment) all come after it.

## A refusal must leave a way to order

WooCommerce renders a lone rate as a hidden input, so «wait for a pick» strands a buyer who was left
with one replacement. For a swap hold, the next classic submit that posts a rate other than the lost
one, listed and selected, is the buyer's pick (they were told the delivery changed): accept it, with
normal pickup validation. An unchanged repeat, an empty value or an unlisted rate stays refused. The
hold of a FAILED carrier (#2126) keeps its stricter rule: it ends on a pick on the form, the lost
rate returning, or an emptied cart.

## Related

- [the shipping-checkout index](../gotcha-index/shipping-checkout.md)
- [a failed rate calculation sticks in the WooCommerce session](a-failed-rate-calculation-sticks-in-the-woocommerce-session.md)
