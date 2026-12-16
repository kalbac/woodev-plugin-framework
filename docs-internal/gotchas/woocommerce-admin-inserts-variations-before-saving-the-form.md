# Gotcha: WooCommerce admin inserts variations before saving the form

## What happens

A background export runs between **Add variation** and **Save changes**. The variation already has
status `publish`, but its price, SKU and other values may still be empty. The later form save
keeps status `publish`, so a second publication transition never arrives.

## Root cause

WooCommerce's `woocommerce_add_variation` AJAX action creates the post immediately.
`WC_Meta_Box_Product_Data::save_variations()` writes the submitted fields in a separate request
and fires `woocommerce_save_product_variation` after saving the variation object.

## Fix

- ❌ Admit an admin-created variation on its initial `wp_after_insert_post` publication event.
- ✅ When `doing_action( 'wp_ajax_woocommerce_add_variation' )` identifies that provisional insert,
  remember the prospective export and admit it through `woocommerce_save_product_variation`.
  Scope the deferred admission to those marked variations. Keep the normal publication path for
  ordinary product and variation saves.

The integration fixture runs both WooCommerce callbacks with a scheduler tick between them.

## Related

- [Catalogue refresh worker](../../woodev/marketplace/feed/class-feed-refresh.php)
- [File publication integration tests](../../tests/integration/Marketplace/FeedPublicationTest.php)
