# `.woocommerce-input-wrapper` is `display: inline`, so an absolutely-positioned child centres on the line box

**Namespace:** `[shipping/checkout]`
**Found:** s90 (25.08.2026).

## The trap

A spinner placed inside a checkout field's wrapper with the usual

```css
.woodev-location-spinner { position: absolute; top: 0; bottom: 0; display: flex; align-items: center }
```

sits slightly high in the field. The operator spotted it on sight; measured on the rig:

| | top | bottom | height | centre |
|---|---|---|---|---|
| `.woocommerce-input-wrapper` | 388 | 418 | 30 | **403** |
| the select2 control inside it | 382 | 432 | 50 | **407** |

WooCommerce's field wrapper is `display: inline`. Its box is therefore a **line box sized by
`line-height`** (30.8px here), not the box of the control it contains. `top: 0; bottom: 0` resolve
against that line box, so the ring centres 4px above the control.

No CSS bridges it: the gap is the theme's `line-height` plus the widget's own padding, neither of
them a constant a stylesheet can encode.

## ✅ What to do

Size the indicator to the box of the control the customer can actually SEE, and keep the CSS as the
fallback for when there is nothing laid out to measure:

```js
var control = host.querySelector( '.select2-selection' ) || field;
var hostBox = host.getBoundingClientRect();
var controlBox = control.getBoundingClientRect();

if ( controlBox.height ) {
    spinner.style.top = ( controlBox.top - hostBox.top ) + 'px';
    spinner.style.height = controlBox.height + 'px';
    spinner.style.bottom = 'auto';
}
```

`.select2-selection`, not `.select2-container`: the selection carries the border the customer reads
as "the field", and is 4px taller than its own container.

`location-typeahead.js`'s own search spinner no longer needs this: since #2116 a wrapper that holds a
suggestion listbox is a block box (below), exactly the size of the input. Select2 fields hold no
listbox, so their wrappers stay inline and the JS above is still required for them.

## The worse half: Firefox gives a zero-width box (#2116, 01.12.2026)

When a theme makes the input block-level (`input { display: block }`), the inline wrapper splits into
fragments. An absolutely-positioned child's containing block is then browser-dependent: Chrome
stretches it across the field, **Firefox takes a zero-width fragment**, so `left: 0; right: 0` yields
a listbox 2px wide (its borders) and the suggestions are invisible. With the DEFAULT inline-block
input both browsers also put `top: 100%` at the bottom of the line box, so the open list covered the
lower 12–14px of the field.

```css
/* ❌ position alone does not make an inline span a usable containing block */
.woocommerce-input-wrapper { position: relative; }

/* ✅ block box, only where a listbox hangs, zero specificity so a theme's own display wins */
:where( .woocommerce-input-wrapper:has( > .woodev-location-listbox ) ) { display: block; }
```

A Chrome-only rig pass cannot see this: check a positioned popup in Firefox as well.

## Related

- [a-cached-asset-under-an-unchanged-ver-reads-as-a-broken-feature](a-cached-asset-under-an-unchanged-ver-reads-as-a-broken-feature.md) — the other rig trap from the same pass
