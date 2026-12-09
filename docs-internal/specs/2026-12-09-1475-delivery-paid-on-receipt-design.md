# Delivery paid on receipt (#1475) — design

**Date:** 2026-12-09  
**Status:** draft — written from the owner's decisions of 26.11.2026 on card
[#1475](https://github.com/kalbac/woodev-plugin-framework/issues/1475); two open questions in §13. Text: r2
(09.12.2026), history in the [revision log](#revision-log).  
**Target:** a framework mechanism plus one change in each carrier plugin and each payment plugin that joins. First
release: **CDEK** with our payment plugins on the **classic checkout**. Scheduled after Wildberries Seller 1.0.  
**Evidence:** the fact base is the [research folder](../research/2026-11-26-pay-delivery-on-receipt/README.md):
**C** = [carriers.md](../research/2026-11-26-pay-delivery-on-receipt/carriers.md), **W** =
[woocommerce.md](../research/2026-11-26-pay-delivery-on-receipt/woocommerce.md), **S** =
[design.md](../research/2026-11-26-pay-delivery-on-receipt/design.md) (a sketch; this spec replaces it where they
differ). Labels: **READ** = framework code read for this spec at `b28fe68f`; **UNVERIFIED** = not read or not run, the
implementing card proves it. `fw:` = `woodev/shipping-method/`, `pay:` = `woodev/payment-gateway/`.

## 0. Binding decisions (owner, card comments, 26.11.2026)

| ID | Decision |
|---|---|
| K1 | First release: CDEK only. Then Russian Post. Yandex only after a separate verification (its own card, later). Ozon Delivery: never. |
| K2 | Only our own payment plugins, any of them. The feature is a **capability**: a carrier plugin says «I can take a delivery-only payment on receipt»; only then does a payment plugin offer the option. |
| K3 | The setting lives in the payment method itself: a checkbox and a merchant-editable notice text with the placeholder `{сумма доставки}`. It is visible only when a delivery method that can do it exists. |
| K4 | A pickup point that cannot take money cannot be chosen in this mode; the buyer is told why. |
| K5 | The recipient is charged exactly the delivery amount shown in the cart. No commission is added. |
| K6 | Russian Post: the sender pays the transfer commission; the merchant guide says so. |
| K7 | Refusal on receipt: in the first version an order note and a section of the merchant guide. Nothing automatic. |
| K8 | No accountant consultation; tax wording is not a design goal. |

Standing rules that apply: the licence gate is the default (no licence in force → no checkout offer); merchant
diagnostics only behind debug mode; settings are on/off plus text, no technical knobs; classic checkout is
release-critical, block checkout is not.

## 1. Goal, scope, non-goals

**Goal.** With a payment method that has the switch on, the buyer pays online for the goods only. The delivery price
is shown as «при получении», is not part of the order total, and is handed to the carrier as «collect this from the
recipient» when the order is exported.

**In scope:** the capability contract, the payment switch, the checkout behaviour, the order record, the guards, the
admin display, the CDEK export, then the Russian Post export.

**Not in scope:**

- Block checkout. The payment module has no Cart/Checkout-blocks bridge (card #1476 is open; no payment-method
  block type exists in `pay:` — READ), so none of our gateways can be chosen there. The shipping half of the plumbing
  already works in blocks (§3); the buyer notice for blocks is card B1 (§12), after #1476.
- Third-party gateways (K2), Yandex, Ozon Delivery (K1).
- Collecting delivery after a full refusal (CDEK «частичная доставка», **C**) — K7.
- Orders created or re-priced in the admin («Создать заказ», #710): the mode arises only at checkout.
- Any automatic commission, and any merchant setting beyond the checkbox and the text.

## 2. Representation: the rate costs 0, the amount lives on the shipping line

Option B of **W**, adopted. While the mode applies to a rate, its **cost and taxes are set to 0** and the real
amount is stored in the rate's meta, which WooCommerce copies onto the order's shipping line.

Consequences, all native WooCommerce behaviour (**W**, read from WooCommerce 10.5.2):

| Topic | Result |
|---|---|
| Order total | = goods (and fees). It equals the money charged online |
| Payment base | unchanged: `Woodev_Payment_Gateway::get_order()` takes `payment_total` from the order total (READ, `pay:class-payment-gateway.php:1466`) |
| Bank item lists (T-Bank D12, kopeck-exact) | natural: there is no delivery line to reconcile |
| Statuses, `payment_complete()` | native; «paid» is true for everything the shop charges |
| Refunds | capped at the goods. A delivery fee the carrier already collected is returned outside the order, by hand (guide) |
| WooCommerce reports | delivery revenue 0 for such orders. Accepted: it is the stated purpose of the feature |
| Taxes | no delivery tax on the order |

**The shipping line meta is the only authority for the amount** (**S**, «Retries and the order meta»: order meta
survives a checkout retry, line meta does not). Three scalar keys on the shipping line — scalars, because the Store
API publishes rate meta as strings:

| Key | Value |
|---|---|
| `_woodev_delivery_on_receipt_amount` | what the recipient pays, tax included, decimal string in the order currency |
| `_woodev_delivery_on_receipt_tax` | the tax part of it, decimal string (`0` without tax) |
| `_woodev_delivery_on_receipt_gateway` | the payment gateway id the mode was applied for |

One derived order meta, `_woodev_delivery_on_receipt_total` (sum over the lines), exists **only** so that list
queries can read it (§8). It is rewritten or deleted on every order build (§6). Export, guards and buyer texts never
read it. These four keys are a **new installed-data contract**: named here once, not renamed later.

## 3. Framework core

### 3.1 The shared class

One new final, static, fleet-wide class, working name `Delivery_On_Receipt`, shaped like `Fee_Payments`
(`fw:class-fee-payments.php`, READ): every plugin calls `register()`, the first call wires the hooks.

It must be loadable when only a payment plugin or only a carrier plugin is active, so it lives outside both modules
or is guarded on both sides; the implementing card picks the place per `wiki/architecture.md` (UNVERIFIED: how the
loader scopes the two modules).

| Method | Answer |
|---|---|
| `declare_carriers( string[] $method_classes )` | sets a request flag when a class returns `true` from `declares_delivery_on_receipt()` (§3.2) |
| `has_carrier(): bool` | that flag — «a delivery that can do it exists» (K3) |
| `is_gateway_enabled( string $gateway_id ): bool` | the gateway is a `Woodev_Payment_Gateway` that supports the feature and has the switch on (§4) |
| `applies( Shipping_Method $method, array $package ): bool` | the whole decision for one package — the table below |
| `due( WC_Order $order ): array` | `{ amount, tax, lines }` summed from the shipping lines' meta; zero when no line carries it |

`applies()` is true only when **all** hold:

1. the package's payment method (`Fee_Payments::PACKAGE_KEY`, else the session's — the same source
   `Shipping_Method::payment_method_for_package()` uses, READ `:3662`) passes `is_gateway_enabled()`;
2. the method's `can_collect_delivery_on_receipt( $package )` is true (§3.2);
3. the buyer pays in the shop currency (the foreign-currency rule of `Foreign_Currency_Payments`, READ: payment on
   receipt is already removed for a framework delivery in a foreign currency);
4. the cart's goods total is above 0 — with free goods there is no payment step and the session only remembers an
   old gateway (**W**, «Zero total»).

A rate whose final cost is 0 (free delivery by threshold or coupon) is left alone: nothing to collect.

### 3.2 Carrier capability (K2)

On `Shipping_Method` (`fw:class-shipping-method.php`):

- `public static function declares_delivery_on_receipt(): bool` — default `false`. Declared on the **class**, exactly
  like `declares_payment_dependent_price()` (READ `:4328`) and for the same reason: on a cold request WooCommerce
  collects the packages before `woocommerce_shipping_methods` constructs the methods (gotcha
  `cart-and-checkout-share-one-shipping-rate-cache-entry`). `Shipping_Plugin::add_hooks()` passes its classes to
  `Delivery_On_Receipt::declare_carriers()` next to the existing `Fee_Payments::declare_payment_dependent_price()`
  call (READ `class-shipping-plugin.php:500`).
- `public function can_collect_delivery_on_receipt( array $package ): bool` — default: the static answer. A carrier
  narrows it per package (country, contract, tariff). Default `false` for every existing method, so an older carrier
  plugin under a newer framework is unaffected.

No new `FEATURE_*` constant: the class-level declaration is the capability, one place to read.

### 3.3 Recalculation and cache identity

- `Fee_Payments::is_used()` (READ `:206`) gains one more reason: `has_carrier()` and at least one gateway with the
  switch on. That turns on everything the mode needs and already exists: the chosen payment method on every package
  (so WooCommerce's rate cache is keyed by it), the classic script that recalculates on a payment change
  (`fee-payments-classic.js`), and the Store API callback for blocks. Gotcha
  `payment-method-change-recalculates-nothing-in-either-checkout` is the reason this plumbing exists.
  UNVERIFIED: whether reading the gateways at `woocommerce_cart_shipping_packages` is safe on a cold request; if not,
  keep a small registry option updated on the gateway's settings save, as `Fee_Payments::REGISTRY_OPTION` does.
- **The switch state travels on the package.** WooCommerce serves a package's rates from the session while the
  package hash is unchanged and does **not** run `woocommerce_package_rates` for them (the cached-rate branch of
  `WC_Shipping::calculate_shipping_for_package()`). The gateway id alone is therefore not enough: a merchant who
  switches the option off for gateway G would leave a buyer with the same cart, address and G on the cached
  zero-cost rate, and the order would still exclude delivery and still be exported for collection. So
  `Delivery_On_Receipt` adds its own key to every package on `woocommerce_cart_shipping_packages`, while
  `has_carrier()` and a payment method is chosen: `woodev_delivery_on_receipt` = `1` or `0`, the answer of
  `is_gateway_enabled()` for that method. Switching the option, or a gateway losing the feature, changes the hash
  and forces a recalculation. Local reference: `License_Gate::add_license_state_to_packages()` (READ
  `fw:class-license-gate.php:273`, package key `woodev_license_state`). A shop with no capable carrier keeps its
  package hashes as they were.
- `Shipping_Method::get_rate_cache_context()` (READ `:3412`) adds `delivery_on_receipt => applies()` **only** for a
  method whose class declares the capability. Every other method keeps its cache identity. Needed because a carrier
  may quote differently in the mode (Russian Post: the declared value becomes mandatory, §10).

### 3.4 The rate rewrite

One static callback on `woocommerce_package_rates` at a very late priority, after any third-party price filter (**W**).
For each rate that belongs to a framework method for which `applies()` is true and whose cost plus taxes is above 0:
write the three meta keys of §2, set cost and taxes to 0. The rate's label is not changed, so the order keeps a clean
method name.

## 4. Payment side (K2, K3)

On `Woodev_Payment_Gateway` (`pay:class-payment-gateway.php`):

- `const FEATURE_DELIVERY_ON_RECEIPT = 'delivery_on_receipt'`. A gateway joins by listing it in its `supports`, the
  existing convention of this class (READ: `FEATURE_*` constants `:88–158`). Opt-in, because the newest framework on
  a site serves every plugin: an untested older payment plugin must not grow new settings on its own.
- `init_form_fields()` (READ `:946`) adds two fields before the concrete gateway's own, only when the gateway
  supports the feature **and** `Delivery_On_Receipt::has_carrier()`:

  | Key | Field | Default |
  |---|---|---|
  | `delivery_on_receipt` | checkbox «Доставка оплачивается при получении» with a two-sentence description: the buyer pays online for the goods only; the delivery price is collected by the delivery service on receipt, where it can do so | `no` |
  | `delivery_on_receipt_notice` | textarea «Текст для покупателя», description names the placeholder `{сумма доставки}` | «Сейчас вы оплачиваете заказ без учёта доставки. При получении нужно будет оплатить {сумма доставки}.» |

  With no capable carrier the fields are absent and a saved `yes` has no effect (`has_carrier()` is part of the
  decision through `applies()`).
- `payment_fields()` (READ `:803`) prints the notice above the gateway's own box when the mode applies to the current
  cart: the saved text with `{сумма доставки}` replaced by the formatted sum over the packages it applied to; an
  empty saved text falls back to the default. The box is part of WooCommerce's payment fragment, which every
  `update_order_review` redraws — no script of ours.

Nothing else changes in the payment module: charge, capture and refund read the order total (**W**).

**Licence.** The payment base has no licence gate of its own (READ: no licence code in `pay:*.php`); each payment
plugin hides its gateway itself (T-Bank D8). A gateway that is not offered cannot be chosen, so the mode cannot start.
A carrier without a licence offers no rate (`License_Gate`, READ `fw:class-shipping-method.php:1092`). No new rule.

## 5. Checkout behaviour (classic)

| Where | What the buyer sees |
|---|---|
| Delivery row (cart and checkout) | «СДЭК — до пункта выдачи: 350 ₽ при получении». Filter `woocommerce_cart_shipping_method_full_label`; WooCommerce prints no price for a zero-cost rate (**W**) |
| Payment box of the chosen gateway | the notice (§4) |
| Order total | goods only |
| Pickup point that takes no money | greyed out with the reason (§7) |

When the chosen delivery cannot collect (another carrier, a destination the carrier excludes, a foreign currency) the
mode simply does not apply: the delivery price is in the total and is paid online as today, no notice. See §13, Q1.

Several packages: the mode is decided per package; the notice shows the sum.

**Diagnostics.** Why the mode did not apply for a package is written to the carrier's debug log only
(`Shipping_Plugin::is_debug_enabled()`, READ `:3286`). Nothing is shown to the merchant or the buyer.

## 6. Order build and retries

Rules from **S**, kept:

1. Export, guards and buyer texts read the shipping lines only.
2. On every order build the derived order meta is recomputed from the lines and **deleted** when no line carries the
   amount: classic `woocommerce_checkout_create_order`, Store API `woocommerce_store_api_checkout_order_processed`.
   The classic hook is **new wiring**: F1 adds one static, fleet-wide callback of `Delivery_On_Receipt` on
   `woocommerce_checkout_create_order`, which runs before the order is saved. `Checkout_Handler::register()` hooks
   the classic `woocommerce_checkout_order_processed` (READ `fw:checkout/class-checkout-handler.php:495`), which runs
   after the save and must not be reused for this. Only the Store API hook-up follows an existing pattern (READ
   `:496`).
3. At the same point (classic: that new pre-save callback) a line whose `_gateway` differs from the order's payment method stops the order with the
   standard «обновите страницу и попробуйте снова» error and forces a recalculation, instead of saving an order whose
   delivery nobody collects.
4. On creation the order gets one note: «Доставка {сумма} оплачивается покупателем при получении. Если покупатель
   откажется от посылки, эта сумма не будет получена.» (K7).

**Pay-for-order page.** WooCommerce does not recalculate shipping there (**W**). For an order whose shipping line
carries the amount, the available gateways are narrowed to those with the switch on — in
`Checkout_Handler::apply_gateway_coordination()` (READ `:4710`), the framework's one static callback on
`woocommerce_available_payment_gateways`. Otherwise a switch to cash on delivery would collect the goods with
delivery 0.

## 7. Pickup points (K4)

`Constraint_Checker::check()` (READ `fw:pickup/class-constraint-checker.php:127`) blocks a point with
`accepts_cod === false` when the payment method is in its cash-on-delivery list, default `[ 'cod' ]`; both callers
build it with the default (`Pickup_Controller` `:307`, `Pickup_Selection_Service` `:66`, READ).

Change: the same test also blocks the point when the mode applies to the chosen method and payment. The reason text
is its own: «В этом пункте нельзя оплатить доставку при получении. Выберите другой пункт или другой способ оплаты.»
Unknown `accepts_cod` stays permissive, as today. The server-side re-check at checkout processing goes through the
same service, so the client gate is not the only gate.

## 8. After the order: buyer and merchant views

| Place | Change | Seam |
|---|---|---|
| Emails, thank-you page, «Мои заказы» | a row «Доставка (оплата при получении): 350 ₽» after the delivery row | `woocommerce_get_order_item_totals` (**W**) |
| Admin order screen | the same row under the delivery total | `woocommerce_admin_order_totals_after_shipping` (UNVERIFIED hook name) |
| «Заказы доставки» row | «350 ₽ при получении» instead of «0 ₽» | `Order_Row_Builder::shipping_total_text()` (READ `:564`) |
| Delivery analytics, «paid by the buyer» | adds the due amount, or delivery looks loss-making | `Analytics_Query` (READ `:543`, reads the order's shipping totals) — joins `_woodev_delivery_on_receipt_total` |
| Statuses, refunds, WooCommerce reports | nothing (§2) | — |

**Refusal (K7).** When the tracked delivery status of such an order becomes `returning` or `returned`
(`Delivery_Status`, action `woodev_shipping_delivery_status_changed`, READ), one order note: «Посылка возвращается:
доставка {сумма} с покупателя не получена.» No refund, no status change, no carrier call.

## 9. Export contract for carrier plugins

A carrier plugin builds its own payload (`Abstract_Shipment_Handler::export()`; the framework gives no payload
builder — READ). The contract is one call: `Delivery_On_Receipt::due( $order )`.

- Amount above 0 → the goods are prepaid, the recipient pays exactly that amount (K5).
- Amount above 0, but the shipment cannot collect it any more (the merchant changed the method, tariff or point after
  the order) → the export is **refused** with a merchant message naming the amount and the reason; never exported
  silently without it.
- The existing licence refusal of the handler is unchanged.

## 10. Per carrier

### CDEK (`woocommerce-edostavka`) — first release

| Item | Rule |
|---|---|
| Capability | `declares_delivery_on_receipt()` true. `can_collect…()` false for a destination in Belarus (CDEK ignores the field there), for a contract that is not order type 1, and when the order currency is not the recipient country's currency (**C**) |
| Currency | `delivery_recipient_cost` is denominated in the **recipient's** currency (**C**, «Limits»). A RUB shop shipping to Kazakhstan would otherwise send 350 as tenge while the checkout promised 350 ₽ (K5). The framework rule of §3.1 (buyer currency = shop currency) does not cover this. No conversion is added: the mode is simply not offered, and delivery is paid online |
| Export | `delivery_recipient_cost` = `due()` amount, with the plugin's existing delivery VAT setting; items `payment.value` stay 0. Today the method returns the shipping total only for the literal `cod` (**C**, `delivery_recipient_cost()` in `class-cdek-order-request.php`). The plugin's existing currency check `assert_currency()` tests the recipient currency only for the literal `cod` (**C**); it is extended to any order with a positive `due()`, the existing contract-currency check kept, so an order that slipped past the capability is refused at export instead of being sent with a wrong amount |
| Points | `accepts_cod` already comes from `allowed_cod` (**C**), so §7 works with no plugin change |
| Moved point | read the order's `warnings`; on `v2_delivery_point_changed` add an order note and store the new point. CDEK does not refuse, it moves the parcel ([gotcha](../gotchas/cdek-moves-the-delivery-point-with-only-a-warning-when-money-is-to-be-collected.md)) |
| Live acceptance | one real parcel before the release: collection, the receipt, the payout registry. The owner's hands (research Q10, answered «по рекомендациям») |

### Russian Post (`woodev-russian-post`) — second

| Item | Rule |
|---|---|
| Capability | false for parcel lockers, for a destination abroad, and for a product without a cash-on-delivery variant or without an ЕСПП number (**C**) |
| Export | the category with cash on delivery; `payment` = `due()` amount; `insr-value` = max( declared goods value, amount ) — the API refuses a payment above the declared value (**C**, probe p2) |
| Quote | the mode counts as cash on delivery for the tariff variant and for insurance; this is why §3.3 keys the rate cache by the mode |
| Guide | the sender pays the transfer commission (K6); insurance of about 1 % of the declared value becomes unavoidable |

### Yandex, Ozon Delivery

Not declared (K1). Yandex gets a verification card later; nothing in the framework waits for it.

## 11. Tests and acceptance

Framework, unit: `applies()` truth table (§3.1); the rate rewrite (amount with tax into meta, cost 0, zero-cost rate
untouched); the package key of §3.3 for a gateway with the switch on, off and without the feature; `due()` over
several lines; order-build resync and deletion; the gateway mismatch stop; the pay-for-order
narrowing; the point verdict and its reason; the settings fields present only with a capable carrier.

On the rig (classic checkout, CDEK and a framework payment gateway with the switch on):

1. Switch on, CDEK pickup: total = goods, the delivery row and the notice show the same amount, the order's shipping
   line carries it, emails and the admin screen show the row.
2. Change the payment method back and forth: the total and the notice follow without a page reload.
3. A point without cash on delivery is greyed out with the reason; the order cannot be placed with it.
4. Fail the payment, then pay by a gateway without the switch — once with an unchanged total, once with a changed
   one: no order meta is left, the export collects nothing.
5. The pay-for-order link of such an order offers only gateways with the switch.
6. Export to CDEK: `delivery_recipient_cost` equals the amount, items are prepaid.
7. A delivery that cannot collect: the delivery price is in the total, no notice.
8. Licence of the carrier or of the payment plugin not in force: the mode cannot be reached.
9. With the mode showing in an open checkout, the merchant switches the option off; the buyer reloads with the same
   cart, address and payment method: the delivery price is back in the total, no notice, the order carries no amount.

## 12. Cards

Titles are in Russian, as on the board. The coordinator creates them after this spec is merged.

| # | Title | Repo | Size | Depends on |
|---|---|---|---|---|
| F1 | «Доставка при получении»: основа — возможность перевозчика, переключатель в способе оплаты, пересчёт тарифа, запись в заказе | framework | L | — |
| F2 | «Доставка при получении»: оформление заказа — текст для покупателя, строка доставки, пункты без приёма денег, страница оплаты заказа | framework | M | F1 |
| F3 | «Доставка при получении»: после заказа — строка в письмах и заказе, «Заказы доставки», аналитика, заметка при возврате | framework | M | F1 |
| C1 | СДЭК: доставка оплачивается при получении — выгрузка, ограничения, предупреждение о переносе пункта | `woocommerce-edostavka` | M | F1–F3 released |
| P1 | Т-Банк «Кредиты и рассрочки»: включить «Доставка оплачивается при получении» | `woodev-vkredit` | S | F1, F2 released |
| A1 | Живая приёмка: одна настоящая посылка СДЭК с оплатой доставки при получении | — (owner's hands) | S | C1, P1 |
| D1 | Инструкции для магазина: настройка, ограничения, отказ при получении, возврат денег | plugin docs | S | C1, P1 |
| R1 | Почта России: доставка оплачивается при получении | `woodev-russian-post` | M | F1–F3 released |
| B1 | «Доставка при получении» в блочном оформлении заказа | framework | S | #1476 |
| Y1 | Яндекс Доставка: проверить обходной путь с нулевой ценой товаров | research | S | later, on the owner's word |

**F1** — §2, §3 (the package key of §3.3 included), §4 (fields and `is_gateway_enabled()`), §6 rules 1–3 with the
new `woocommerce_checkout_create_order` callback, §9 `due()`. Acceptance: unit tests of §11 for those parts; rig
step 9; a carrier that does not declare the capability and a gateway that does not support the feature behave
byte-for-byte as before (cache identity, settings form); the four meta keys are named in the public docs of the
module.

**F2** — §4 notice, §5, §6 pay-for-order, §7. Acceptance: rig steps 1–5, 7, 8 with a test carrier method or CDEK on a
development branch; measured in a real browser. Of step 1 only the checkout part belongs to F2: the total, the
delivery row, the notice and the amount on the order's shipping line. The email and admin rows of step 1 are F3's.

**F3** — §6 rule 4, §8. Acceptance: the row in the three buyer views and the admin screen (the second half of rig
step 1); the orders page and the
analytics figure for one such order; the return note fires once.

**C1** — §10 CDEK. Acceptance: rig step 6 on the production API with a registered and deleted order, as in the
research probe; the Belarus, contract-type and recipient-currency exclusions (a RUB order to Kazakhstan does not
offer the mode, and its export with a positive `due()` is refused by the currency check); a moved point produces the note. `Refs`, not `Closes`, in
the plugin PR.

**P1** — add the feature to the gateway's `supports`; confirm the bank's item list reconciles for an order with a
zero delivery line. Acceptance: one demo application for such an order.

**D1** — the merchant guide sections for both plugins: how to switch it on, which points and destinations are
excluded, that the amount is exactly the cart's delivery price (K5), what happens on refusal and how a collected fee
is returned (K7). Written for a WordPress novice; no framework vocabulary.

**R1** — §10 Russian Post, plus K6 in its guide. Acceptance: an order created and deleted in the test cabinet with
`payment` = the amount; a locker and a foreign destination do not offer the mode.

**B1** — the notice and the delivery row in the Checkout block. The shipping half needs nothing new (§3.3).

Release order: F1 → F2 and F3 in parallel (disjoint files: checkout and pickup against orders admin) → the complete
rig scenario of §11 once both are merged → one framework release → C1 and P1 → A1 → plugin releases with D1 → R1.

## 13. Open questions for the owner

**Q1. A delivery that cannot collect, chosen together with a payment method that has the switch on.** Example: the
shop also offers Yandex, or CDEK to Belarus.

- ★ Recommended: the delivery price is paid online as today, with no notice. The buyer never loses a delivery or a
  payment option, and the checkout stays truthful.
- Alternative: hide that payment method for such a delivery. Stricter, but the buyer sees payment methods appear and
  disappear, and a shop with one payment method could end up with none.

**Q2. The first payment plugin.** The only payment plugin on framework v2 today is T-Bank «Кредиты и рассрочки».

- ★ Recommended: it is the first (card P1), and every later payment plugin switches the feature on from its first
  release.
- Alternative: wait for a new payment plugin and launch the feature with it.

## 14. Risks kept in view

- Collection, the carrier's receipt and the payout are unproven until card A1 (**C**: nothing was shipped).
- CDEK moves a parcel to another office instead of refusing (§10); C1 surfaces it but cannot prevent it for a point
  whose `allowed_cod` is unknown.
- A merchant's contract may not allow collection from the recipient; the guide says to check it (D1).

## Revision log

- **r2, 09.12.2026** — the four findings of the critic review of PR #2297 (head `aadcb5c3`): the switch state on the
  package so that WooCommerce's own rate cache cannot keep a stale zero-cost rate (§3.3, rig step 9); CDEK's
  recipient-currency rule in the capability and in the export check (§10); F2's acceptance no longer needs F3 (§12);
  the classic pre-save hook is named as new wiring, not an existing one (§6).
- **r1, 09.12.2026** — first draft.

## Related

- [Research: pay for goods online, pay delivery on receipt](../research/2026-11-26-pay-delivery-on-receipt/README.md)
- [Owner questions and recommendations](../research/2026-11-26-pay-delivery-on-receipt/owner-questions.ru.md)
- [T-Bank v2 decisions (D6, D8, D12)](../research/2026-10-26-tbank-v2/decisions.md)
- [CDEK moves the delivery point](../gotchas/cdek-moves-the-delivery-point-with-only-a-warning-when-money-is-to-be-collected.md)
- [A payment-method change recalculates nothing](../gotchas/payment-method-change-recalculates-nothing-in-either-checkout.md)
- [Cart and checkout share one rate cache entry](../gotchas/cart-and-checkout-share-one-shipping-rate-cache-entry.md)
- [SP-11 block checkout design](2026-10-04-sp11-block-checkout-design.md)
