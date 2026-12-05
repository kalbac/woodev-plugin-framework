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

// right: the framework's own comparisons read the converted copy
$shop_package = Shop_Currency::package( $package );
// and the carrier gets it only when its method declared FEATURE_SHOP_CURRENCY
```

- **A new framework behaviour reaches old plugins through ANOTHER plugin.** The loader runs the newest framework
  copy among the active plugins, so «unaffected until that plugin bundles it» is false: an old CDEK next to a newer
  Yandex runs the new base class. Converting the carrier's package by default would have handed CDEK (which picks its
  calculator currency from `get_woocommerce_currency()`) shop-currency amounts under the buyer's currency code. So
  the conversion of the carrier's package is opt-in (`FEATURE_SHOP_CURRENCY`); the framework's own threshold and
  limits are always converted.
- **Contract of the opt-in:** quote in the shop currency; a calculator currency comes from
  `get_option( 'woocommerce_currency' )`.
- Without the opt-in a percentage markup on the order amount and the declared value stay in the buyer's currency.
- The opt-in itself is part of the cache identity (`shop_currency_carrier`): both modes see the same converted
  amounts, so without it the release that switches a method on keeps serving the old mode's quote.
- The raw package and the currency code do not identify the conversion, so the rate-cache key carries the converted
  amounts (`shop_amounts`); without them a moved exchange rate hits a stale rate.
- The framework converts inside the method only. Rewriting the package on `woocommerce_cart_shipping_packages`
  would make the multi-currency plugin convert it a second time for core Free shipping.
- FOX publishes `woocs_back_convert_price`; pass `true` as the second argument, or its display-only mode (amounts
  stay in the shop currency) is divided by the rate too.
- Gate on `has_filter()` before reading `get_option( 'woocommerce_currency' )`: a unit test that never mocked
  `get_option` otherwise fails in any method calculation.
- Not covered: `$line['data']->get_price()` and `WC()->cart` totals.
- An ORDER keeps the buyer's amounts too (#2209). `Order\Order_Currency` converts by the rate saved in the order
  (FOX `_woocs_order_rate`, order units per shop unit, valid only while `_woocs_order_base_currency` is still the shop
  currency; other plugins: `woodev_shipping_order_currency_rate`). Export conversion follows the same opt-in; a foreign
  cash-on-delivery order is refused for every carrier on the base export (owner, 05.12.2026). The admin wizard converts
  both ways server-side (`order_id` on the rates route), per method and only for the opted-in ones.
- Checkout refuses what export refuses (#2238): `Checkout\Foreign_Currency_Payments` removes payment on receipt while a
  framework delivery is chosen and `get_woocommerce_currency()` (on order-pay: the order's currency) is not the shop's.
  The cart side reads the SESSION's chosen rates: a Store API request has no `$_POST['shipping_method']`. FOX without
  multiple-currency mode answers the shop currency on checkout, Store API and `checkout_process` (1.5.8 source), so
  display-only currencies keep cash on delivery.
- An existing order is paid on two paths, and the cart answers for neither. The `order-pay` query var is the
  client's: trust it only on the checkout page or during `wp` (`WC_Form_Handler::pay_action()` takes the pay form from
  ANY address), with the order key (`?key[]=` is an array) and outside `wc_ajax_*`. Store API
  `POST /wc/store/v1/checkout/{id}` has no endpoint at all: the order id comes from the dispatched request, batches
  included. State kept across a REST dispatch must not rely on `rest_request_after_callbacks`: an exception skips it
  and a batch or a persistent worker lives on. Run the callback on `rest_dispatch_request` inside `try/finally`.
- No rate = refuse, never pass the amount through: `to_shop()` / `from_shop()` throw. The method of an order is looked up
  by its zone instance and, once that instance is removed, among the registered methods, or the refusal disappears.
- The export asks the shop currency (`get_option`) before it reads the order: a unit test calling `export()` must stub
  `get_option`, once any earlier test has defined it.
- The back conversion rounds to the buyer currency's decimals, so a cart exactly at a threshold may land a little
  above or below it.

## Related

- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md)
- [../gotcha-index/shipping-checkout.md](../gotcha-index/shipping-checkout.md)
