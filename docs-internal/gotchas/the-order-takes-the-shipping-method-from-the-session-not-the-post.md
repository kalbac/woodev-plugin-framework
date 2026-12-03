# The order takes the shipping method from the session, not from the post

**Card:** #1825 (live shop: 2 of 66 pickup orders in a week were placed without a point).

## Root cause

`WC_Checkout::create_order()` builds the shipping lines from `WC()->session`'s
`chosen_shipping_methods`. A classic submit whose `shipping_method[0]` is absent or empty leaves the
choice from the last `update_order_review` in place, so the order is placed with it. A check that
reads only `$_POST['shipping_method']` sees `''`, decides the method needs no pickup point, and lets
the order through.

At `woocommerce_checkout_process` the session is not yet updated with this submit
(`update_session()` runs after the hook), so neither source alone is enough.

## ❌ Wrong

```php
$method = $_POST['shipping_method'][0] ?? ''; // '' reads as "no pickup method".
```

## ✅ Correct

```php
// In a classic submit hook: the posted method, else the session's choice.
$method = Checkout_Handler::submitted_method_id();
```

The fallback is for the submit hooks only, and only while the cart needs shipping: a virtual cart
places no shipping line, and a page render or pay-for-order has no submit to stand in for.
The Store API path reads the order's own shipping line instead.

## Limit

`woocommerce_checkout_process` predicts the order's method. If WooCommerce's recalculation for the
posted address replaces the session's choice with a default, the prediction can differ. The session
is final only from `woocommerce_after_checkout_validation`.

## Related

- [the shipping-checkout index](../gotcha-index/shipping-checkout.md)
- [a failed rate calculation sticks in the WooCommerce session](a-failed-rate-calculation-sticks-in-the-woocommerce-session.md)
