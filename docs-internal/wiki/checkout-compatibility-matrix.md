# Checkout compatibility matrix — third-party plugins

> Compiled reference. Last compiled: 2026-12-05.

What happens when a popular third-party plugin shares a checkout with the framework (card #1647).
Measured against framework `main` 96839afd on a disposable wp-env: WordPress 7.1.5, WooCommerce
11.3.1, framework fixtures (test shipping, realistic shipping, test payment gateway), shop base
country RU.

Evidence labels: **rig** — a real run; **code** — read, not run; **not checked** — no claim either way.

Only the free or public builds were available. No premium build was on the machine, and none was
downloaded from anywhere unofficial or bought.

| Plugin | Build measured | Premium / full build |
|---|---|---|
| Checkout Field Editor for WooCommerce (ThemeHigh) | free 2.2.2, wordpress.org | Pro — not checked (no code or licence) |
| FOX — Currency Switcher | free 1.5.8, wordpress.org | paid — not checked (no code or licence) |
| WooCommerce Subscriptions | `woocommerce-subscriptions-core` 8.2.0 library, public archived GPL repository | full extension — not checked (no code or licence) |

## Checkout Field Editor 2.2.2

| Case | Result | Evidence |
|---|---|---|
| Installed, nothing configured, classic and block | works | rig |
| Classic: city, state, postcode disabled; carrier has only a pickup field | order placed; the framework restores a required city, state and postcode stay removed | rig |
| Classic: same, carrier with a location layer | order placed; state and city restored, postcode stays removed and the order has an empty postcode; pickup point list and selection work off the restored city | rig |
| Classic: restored state and city placement | works since #2181 — both come back with WooCommerce's stock priority and layout class and sit before phone and e-mail (before the fix: no `data-priority`, after e-mail) | rig (disposable wp-env, WC 11.3.1) |
| Classic: city made "optional" with the required-override setting | works since #2182 — the framework drops the editor's `thwcfd-optional` class together with restoring `required`, so the row keeps its asterisk (before the fix: label said optional, the server refused the empty city) | rig (disposable wp-env) |
| Classic: field relabelled | the carrier's non-empty field label wins (by design) | rig |
| Block: city, state, postcode disabled, no carrier plugin, buyer in the base country | order placed | rig |
| Block: same, with a framework shipping plugin, buyer in the base country | works since #2180 — order placed; the city is shown and required, state and postcode stay hidden (before the fix: the order could not be placed and nothing was shown). Measured with a flat rate; the carrier's own pickup order was not placed | rig (disposable wp-env) |
| Block: same, with a framework shipping plugin, buyer outside the base country | works since #2218 — order placed from KZ and BY in an RU shop (before the fix KZ was refused on a hidden `shipping_state`); the city is shown and required, state and postcode stay hidden and are saved empty. Measured with a flat rate | rig (disposable wp-env, WC 11.3.1) |
| Block: same, no carrier plugin, buyer outside the base country | order cannot be placed — the editor's own defect | rig |
| Block: city, state, postcode "optional" | order placed; city stays required (framework), the other two are optional | rig |
| Block: custom field added by the editor | rendered, saved on the order, order placed with a carrier plugin | rig |
| Fees tied to a shipping method, `woocommerce_blocks_validate_location_address_fields`, conditional logic | Pro only — not found in the free build | not checked |
| A carrier that prices by postcode, with the postcode field removed | — | not checked |

Why #2180 happened: the editor marks the hidden block fields `hidden` but leaves them `required`. A
buyer in the base country is saved by WooCommerce copying the `default` locale into that country;
the framework's locale policy created a partial entry for every shipping country first, so the copy
never happened. The policy now starts the base country's entry from that default, and shows the city
again because it requires it. Other shipping countries get the default's hidden-and-optional state
and postcode (#2218). See [the gotcha](../gotchas/a-partial-country-locale-entry-stops-woocommerce-seeding-it-from-default.md).

## FOX Currency Switcher 1.5.8 (multiple-currency mode, "pay in the selected currency")

| Case | Result | Evidence |
|---|---|---|
| Shipping cost with a comma decimal separator (the card's hypothesis: the cost becomes a `"123,45"` string) | **not confirmed** — rate costs stay dot-decimal; the plugin's separator property is declared `.` and never reassigned | rig + code |
| Classic and block orders in RUB and USD | placed; the USD order is stored in USD with the rate and base currency in order meta | rig |
| Framework rate cache across currencies | the currency is part of the cache context | code |
| A gateway that does not list the buyer's currency | hidden on classic and block | rig |
| A gateway that lists the buyer's currency | offered, receives an order in that currency | rig |
| T-Bank instalments plugin with a non-RUB buyer currency | v2 is RUB-only by [its spec](../specs/2026-10-27-tbank-v2-plugin-design.md) (D11), so the gateway should be hidden; its code was not on the machine | code (spec) |
| WooCommerce core free shipping minimum | converted correctly | rig |
| Framework "free shipping from" threshold | was broken (shop-currency threshold against a buyer-currency amount); fixed in #2183: the threshold is measured on amounts converted back to the shop currency (`Shop_Currency`) | rig (bug); unit tests, and the converter against real FOX 1.5.8 in a throwaway Playground (fix) |
| Min/max order amounts | same cause, fixed by the same conversion (#2183) | unit tests |
| Percentage markup on the order amount, amounts a carrier reads from the package (declared value) | converted only for a method that declares `FEATURE_SHOP_CURRENCY` (#2183); others keep buyer-currency amounts | unit tests |
| Export of an order placed in another currency (declared value, item prices, cash on delivery) | #2209: cash on delivery is refused (#2238: and no longer offered at checkout or on the pay-for-order page); declared value, services and `Carrier_Order_Lines::from_order_in_shop_currency()` use the rate saved in the order for a method with `FEATURE_SHOP_CURRENCY`; a carrier's own reads of the order are the plugin's to convert | unit tests, FOX 1.5.8 source |
| Editing such an order in the admin wizard | for an opted-in method line prices are converted for the quote and tariffs back; without a rate it offers none and a new unpriced line is refused (#2209) | unit tests |
| Fixed-amount shipping modes, geolocation, other currency modes, paid features | — | not checked |

## WooCommerce Subscriptions (core library 8.2.0 only)

The full extension is **not checked: no code or licence**. The rows below describe the public core
library, loaded by a probe mu-plugin.

| Case | Result | Evidence |
|---|---|---|
| Rate cache (#958) with recurring carts, classic checkout | works — the initial and recurring packages share a cache context, so no extra carrier calls; a sign-up fee changes the amount and gets its own key, as expected | rig (cache support forced on the fixture methods) |
| Shipping method without the rate cache feature | calculated once per package, recurring packages included | code |
| Pickup point and carrier meta on the subscription and on a renewal order | works — point meta, the framework order marker, the shipping item with its meta and the city are all copied | rig |
| Gateways for a subscription cart | the framework payment layer declares no subscription support — tracked in #1649 | code; with the core library alone the rig offered only `woocommerce_payments` |
| Block checkout, trials, automatic renewal payments, switching and resubscribing, export of renewal orders | — | not checked |

## Re-running

- The block-checkout branch of the field editor only registers its locale filters when the checkout
  page contains the block.
- The editor decides WooCommerce is inactive when wp-env installs it under another folder name; see
  [the gotcha](../gotchas/wp-env-names-the-woocommerce-folder-after-the-zip-and-third-party-plugins-see-no-woocommerce.md).

## Related

- [../gotcha-index/shipping-checkout.md](../gotcha-index/shipping-checkout.md) — checkout field layer traps
- [../specs/2026-10-27-tbank-v2-plugin-design.md](../specs/2026-10-27-tbank-v2-plugin-design.md) — the T-Bank currency decision
- [architecture.md](architecture.md) — where the checkout, rate and payment layers live
