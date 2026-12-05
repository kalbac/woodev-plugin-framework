# Gotcha: [shipping/checkout] A checkout field put back without `priority` lands at the end of the form

> Tags: checkout fields, field editors | Session: card #2181

## What happens

A field editor disables «Город» and «Регион» (it removes them from `woocommerce_billing_fields`).
The framework puts them back for the carrier, and they render after «Email».

## Root cause

`Checkout_Handler::inject()` added a missing field with only the keys the descriptor owns. Without
`priority` WooCommerce cannot place the field in PHP, and the row gets no `data-priority` for
`address-i18n.js` to sort by. The layout `class` is lost the same way.

## Fix

❌ `$existing = $checkout_fields[ $section ][ $id ] ?? [];`

❌ fall back to the whole stock template: a restored `state`/`postcode` then carries WooCommerce's
`validate`, and an order that placed before can be refused (a typed region name need not match
WooCommerce's list).

✅ take only `priority` and `class` from `WC()->countries->get_default_address_fields()`
(unprefixed keys).

## Related

- [js-hidden-checkout-field-is-still-required-server-side.md](js-hidden-checkout-field-is-still-required-server-side.md) — the other way server and form disagree
- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md) — the run that found it
