# Gotcha: [shipping/checkout] A field editor's row class turns a required field back into «(optional)»

> Tags: checkout fields, field editors | Session: card #2182

## What happens

Checkout Field Editor 2.2.2 with its «required» override on, «Город» made optional, a framework
shipping plugin active: the buyer reads «City (optional)», sends it empty, and the order is refused
with «… is a required field».

## Root cause

The editor writes `required => false` **and** the row class `thwcfd-optional`. The framework set
`required => true` again but kept the class. The editor's checkout script runs after every
`country_to_state_changing` and rewrites each row carrying the class: asterisk out, «(optional)» in.
PHP renders the label correctly; only the browser is wrong.

## Fix

❌ `$fields['billing']['billing_city']['required'] = true;`

✅ `$fields['billing']['billing_city'] = Checkout_Field_Policy::require_field( $fields['billing']['billing_city'] );`

Every place where the framework takes requiredness back goes through that helper. Its marker list
holds only measured classes (the free editor); the paid build was not inspected.

## Related

- [js-hidden-checkout-field-is-still-required-server-side.md](js-hidden-checkout-field-is-still-required-server-side.md) — the other way server and form disagree
- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md) — the run that found it
