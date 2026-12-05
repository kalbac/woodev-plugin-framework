# A shipping package carries the buyer's currency; the method's settings and the carrier's price do not

**Topic:** `[shipping/checkout]` · **Recorded:** 2026-12-05 (#2183)

## What happens

FOX — Currency Switcher 1.5.8, «pay in the selected currency»: the package a shipping method receives holds
converted amounts (`contents_cost = 12.5` for a 1000 RUB cart in USD). FOX then converts every rate cost itself
on `woocommerce_package_rates`, and back-converts the cart total only for WooCommerce's own Free shipping. A method
that compares package amounts with its settings is wrong both ways, and an amount added to the carrier price (a
percentage of the order) is converted twice.

## Wrong and right

```php
// wrong: a shop-currency threshold against whatever currency the package is in
$free = (float) $package['cart_subtotal'] > $threshold;

// right: calculate_rate() and the order-amount limits convert the package once
$package = Shop_Currency::package( $package );
```

- **Carrier contract:** amounts arrive in the shop currency, so quote in it: a calculator currency comes from
  `get_option( 'woocommerce_currency' )`, not `get_woocommerce_currency()`. The CDEK v2 rate service picked the
  latter when the review of PR #2210 read it; it breaks once that plugin bundles a framework with the conversion.
- The raw package and the currency code do not identify the conversion, so the rate-cache key carries the converted
  amounts (`shop_amounts`); without them a moved exchange rate hits a stale rate.
- The framework converts inside the method only. Rewriting the package on `woocommerce_cart_shipping_packages`
  would make the multi-currency plugin convert it a second time for core Free shipping.
- FOX publishes `woocs_back_convert_price`; pass `true` as the second argument, or its display-only mode (amounts
  stay in the shop currency) is divided by the rate too.
- Gate on `has_filter()` before reading `get_option( 'woocommerce_currency' )`: a unit test that never mocked
  `get_option` otherwise fails in any method calculation.
- Not covered: `$line['data']->get_price()`, `WC()->cart` totals, and an ORDER's totals (order currency).
- The back conversion rounds to the buyer currency's decimals, so a cart exactly at a threshold may land a little
  above or below it.

## Related

- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md)
- [../gotcha-index/shipping-checkout.md](../gotcha-index/shipping-checkout.md)
