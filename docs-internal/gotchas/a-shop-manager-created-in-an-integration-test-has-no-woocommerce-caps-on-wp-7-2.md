# gotcha: a `shop_manager` created in an integration test has no WooCommerce caps (WP 7.2) — reload the roles after WC installs

**Namespace:** `[testing/integration]`
**Discovered:** 09.12.2026 (the "WP latest / WC latest-stable / PHP 8.2" job went red on every PR: 22 errors, 107 failures)

## Symptom

Every integration test that acts as a shop manager answers **403** (`rest_forbidden`, `woodev_records_forbidden`),
or fails on `Undefined array key "rows"` / `"providers"` (the 403 body has no such key), or
`The settings submenu must be registered`. `current_user_can( 'manage_woocommerce' )` is `false` for a
`shop_manager` user although the role row in the database holds it. The pinned WP 6.4 and WP 6.6 cells stay green.

## Cause — not WooCommerce

Reproduced with **WP 7.2 + WC 9.3.0** (the pinned WC) — identical failures; so it is the WP side of "latest", not WC 11.3.1.

The test library wipes the database; WooCommerce then installs itself in the test process on `init` 5 and
`WC_Install::create_roles()` calls `add_role( 'shop_manager', … 39 caps )` followed by
`$wp_roles->add_cap( … )` for the ~54 shop caps. `WP_Roles::add_cap()` writes only the option-backed
`$roles` array, never the `WP_Role` objects, and `WP_User::get_role_caps()` reads the objects. So for the rest of
that process a `shop_manager` has 39 caps. Production never sees it (the next request builds the roles from the
database); only a same-process install does. On WP ≤ 6.6 the roles were evidently built after the install, so the
trap stayed hidden.

## Fix

`tests/bootstrap.php`: a `tests_add_filter( 'init', fn() => wp_roles()->for_site(), 6 )` — right after WC's
install at priority 5 — rebuilds the role objects from the database. Not a skip, not a version pin.

## Same run, second cause (test-only)

`ProductWriterTest` asserted `'<p>Текст</p>alert(1)'` for a description with `<script>alert(1)</script>`; WP 7.x kses drops
the element **with its body**. The assertion now checks the prefix and the absence of `<script`.

## Related

- [integration-test-global-admin-hooks-output-and-submenu-accumulation](integration-test-global-admin-hooks-output-and-submenu-accumulation.md) — the other "green on pinned cells, red on latest" integration trap.
