# Gotcha: [woocommerce/ajax] `is_admin()` is true in a storefront `admin-ajax.php` request

> Tags: woocommerce, shipping, ajax | Card: #2229

## What happens

A theme adds to the cart through `admin-ajax.php` and every carrier method disappears from the cart and
checkout. Nothing is logged and no hidden reason is reported. A reload does not help.

## Root cause

`is_admin()` answers «does the request go through wp-admin», and `admin-ajax.php` does, whoever sent it.
WooCommerce loads the cart there and recalculates it. A carrier veto keyed on `is_admin()` returned no
rate, and WooCommerce kept the empty list in the session until the package hash changed.

## Fix

```php
// ❌ wrong — also vetoes the buyer's own AJAX add-to-cart
if ( is_admin() && did_action( 'woocommerce_cart_loaded_from_session' ) ) {
	return false;
}

// ✅ correct — only a wp-admin screen
if ( is_admin() && ! wp_doing_ajax() && did_action( 'woocommerce_cart_loaded_from_session' ) ) {
	return false;
}
```

An AJAX request sent from wp-admin is no longer separated from a storefront one; WooCommerce's own order
editing never calculates cart shipping, so it asks no carrier either way.

## Related

- [WooCommerce gotcha index](../gotcha-index/woocommerce.md) — neighbouring request-context traps
