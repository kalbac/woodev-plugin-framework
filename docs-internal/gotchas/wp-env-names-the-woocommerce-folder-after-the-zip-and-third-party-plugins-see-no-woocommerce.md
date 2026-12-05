# Gotcha: [rig/fixtures] A third-party plugin sees no WooCommerce under wp-env's folder name

> Tags: wp-env, compatibility runs | Session: card #1647

## What happens

A compatibility run on a wp-env with WooCommerce installed from a zip shows "the third-party plugin
changes nothing". Checkout Field Editor 2.2.2 had silently not loaded its checkout code, so the
first measurements were void.

## Root cause

wp-env names the plugin folder after the zip (`woocommerce.latest-stable`). Many plugins test for
`woocommerce/woocommerce.php` in the active plugin list.

## Fix

❌ list the zip URL under `plugins`.

✅ mount an unpacked copy as `wp-content/plugins/woocommerce` through `mappings` and activate that.
Then prove the third party is live (one visible effect) before reading any negative result.

## Related

- [grep-through-wp-env-run-loses-the-include-glob-and-the-wc-directory-is-not-called-woocommerce.md](grep-through-wp-env-run-loses-the-include-glob-and-the-wc-directory-is-not-called-woocommerce.md) — the same folder name, another trap
- [../wiki/checkout-compatibility-matrix.md](../wiki/checkout-compatibility-matrix.md) — the run that hit it
