# Gotcha: [shipping/checkout] A checkout field put back without `priority` lands at the end of the form

> Tags: checkout fields, field editors | Session: card #2181

## What happens

A field editor disables «Город» and «Регион» (it removes them from `woocommerce_billing_fields`).
The framework puts them back for the carrier, and they render after «Email».

## Root cause

`Checkout_Handler::inject()` added a missing field with only the keys the descriptor owns. Without
`priority` WooCommerce cannot place the field in PHP, and the row gets no `data-priority` for
`address-i18n.js` to sort by. `class`, `autocomplete` and `validate` are lost the same way.

## Fix

❌ `$existing = $checkout_fields[ $section ][ $id ] ?? [];`

✅ fall back to `WC()->countries->get_default_address_fields()` (unprefixed keys; add
`country_field` to `state`, as `get_address_fields()` does). Leave `required` out, so putting a
field back never changes what the server demands.

## Related

- [js-hidden-checkout-field-is-still-required-server-side.md](js-hidden-checkout-field-is-still-required-server-side.md) — the other way server and form disagree
- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md) — the run that found it
