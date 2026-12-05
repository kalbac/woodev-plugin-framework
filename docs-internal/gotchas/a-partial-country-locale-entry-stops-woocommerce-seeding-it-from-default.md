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

✅ when the base country has no entry, either write nothing or start it from
`apply_filters( 'woocommerce_get_country_locale_default', WC()->countries->get_default_address_fields() )`
— what core itself would copy. Fixed in #2180 (`Checkout_Field_Policy::seed_base_country()`).

Inheriting the default is only half: the settlement invariant also writes `city.required = true`,
and a city the editor hid stays hidden in the block's own default fields. `required` without
`hidden = false` is the same dead button, so the invariant writes both.

## The other shipping countries (#2218)

Seeding covers the base country only. For any other country the block checkout fills the keys the
entry leaves out from its own default fields, and Checkout Field Editor (free, 2.2.2) leaves a
disabled state or postcode there `hidden: true, required: true`, while the default *locale* has it
hidden and optional. Its own locale filter (priority 999) only touches countries that already have an
entry. So a buyer outside the base country could not order, with or without our plugins.

✅ for every shipping country, repeat `hidden`/`required` of `state` and `postcode` when the default
locale has the field hidden **and** optional; leave a country that says `hidden: false`
(`Checkout_Field_Policy::inherit_hidden_fields()`).

Test a locale filter with a third party that edits `default` only; an empty shop will not show this.
Run `get_country_locale()` from WP-CLI and the invariant is absent: with no cart nothing needs
shipping, so only a browser order shows the real locale.

## Related

- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md) — the measured matrix
