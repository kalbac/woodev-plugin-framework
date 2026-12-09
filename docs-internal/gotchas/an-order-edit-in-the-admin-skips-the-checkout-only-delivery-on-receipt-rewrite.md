# Gotcha: [shipping/orders] An admin order edit skips the checkout-only «delivery on receipt» rewrite and drops the amount

> Tags: delivery on receipt, order editor | Session: card #2311

## What happens

An order whose delivery is paid on receipt has a shipping line of 0 ₽ and the amount (350 ₽) on the line's meta. The
manager opens it in «Заказы доставки», refreshes the same rate and saves without touching the price:
`Delivery_On_Receipt::due()` goes 350 → 0, and the next export asks the carrier to collect nothing.

## Root cause

The amount reaches a line only through `Delivery_On_Receipt::move_cost_to_rate_meta()`, which is hooked on
`woocommerce_package_rates` — the checkout's cart and session. The admin rate calculator quotes straight from the method,
so an admin quote carries no amount; the wizard replaces the line's meta with the quote's, and
`Order_Editor::apply_shipping_line()` removed the old line and wrote the new one.

## Fix

❌ Trusting the shipping line meta of the request (or the wizard) for the amount.

✅ `Order_Editor::apply_shipping_line()` ends in `Delivery_On_Receipt::apply_to_edited_line()`: the amount is kept for the
same rate at a price of 0, moved from a typed price the way the checkout moves a rate's price, and never read from the
request. An edit that would lose it (the payment method no longer has the mode on) is refused first by
`Delivery_On_Receipt::edit_refusal()`. Any new code that writes a shipping line outside the checkout goes through the same call.

## Related

- [cdek-moves-the-delivery-point-with-only-a-warning-when-money-is-to-be-collected.md](cdek-moves-the-delivery-point-with-only-a-warning-when-money-is-to-be-collected.md) — what the carrier does with the amount
