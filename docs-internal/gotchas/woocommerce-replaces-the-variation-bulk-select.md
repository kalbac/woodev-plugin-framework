# WooCommerce replaces the Variations bulk select after attributes change

The native bulk action calls `triggerHandler( action + '_ajax_data', data )` on
the select. This event does not bubble. WooCommerce can replace the whole toolbar
after saving attributes, so a direct listener attached only on page load also
disappears. The original bulk action then runs without the listener's confirmation.

## Fix

❌ A delegated handler never receives the custom event.

```js
$( document ).on( action + '_ajax_data', 'select.variation_actions', preview );
```

✅ Bind on the current select and repeat the binding after WooCommerce loads variations.

```js
function bindPreview() {
	const event = action + '_ajax_data.examplePreview';
	$( '#variable_product_options select.variation_actions' ).off( event ).on( event, preview );
}

bindPreview();
$( document ).on( 'woocommerce_variations_loaded', bindPreview );
```

Returning `null` cancels the native dispatch. Replay the Go button or the select's
change event after an asynchronous confirmation, according to the control on the page.

## Related

- [Existing listings before export](../wiki/marketplace-admin.md#existing-listings-before-export-af9-2106)
- [WooCommerce gotchas](../gotcha-index/woocommerce.md)
