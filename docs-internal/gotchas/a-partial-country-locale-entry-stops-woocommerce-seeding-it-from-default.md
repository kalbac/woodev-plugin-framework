# Gotcha: [shipping/checkout] A partial country locale entry stops WooCommerce seeding it from `default`

> Tags: locale, block-checkout, third-party | Session: card #1647

## What happens

With a field editor that hides state, city and postcode, the block checkout of a shop with a
framework shipping plugin cannot place an order: a hidden `shipping_state` fails validation and the
button does nothing (#2180).

## Root cause

`WC_Countries::get_country_locale()` copies `locale['default']` into the shop base country only when
that country has no entry yet. `Checkout_Field_Policy::locale_contribution()` creates a fresh entry
for every shipping country (priority, `city.required`), so the base country loses whatever another
plugin put into `default` — here `hidden: true, required: false`. Blocks then falls back to its own
default fields, which the editor had left `hidden: true, required: true`.

## Fix

❌ create `$locale[ $country ]` from nothing and fill only the keys you care about.

✅ when the base country has no entry, either write nothing or start it from `$locale['default']`.
The code fix is tracked in #2180.

Test a locale filter with a third party that edits `default` only; an empty shop will not show this.

## Related

- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md) — the measured matrix
