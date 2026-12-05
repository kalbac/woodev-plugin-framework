# `uninstall.php` runs the deleted plugin's own framework copy, which may be older than the site's tables

**Tags:** `[lifecycle/uninstall]` · found 2026-11-26 (critic on PR #2046), fixed 2026-12-05 (#2047)

## Root cause

On a live site the newest bundled framework wins, so its `Schema` creates the tables of every marketplace plugin. When that
newer plugin is switched off and an older one is deleted with «Удалять данные при удалении плагина» on, `uninstall.php` loads
the deleted plugin's own copy. Its `Schema` does not list a table added later, so the table stays (Ozon Seller 2.0.0, copy
2.1.19, `seller_actions` of revision 7).

## ❌ Wrong

```php
// Knows only the tables this copy was shipped with.
foreach ( $schema->table_names( $wpdb->prefix ) as $table ) { /* DROP */ }
```

## ✅ Correct

The copy that creates records what it created; the copy that removes reads the record as well.

```php
Uninstaller::remember_tables( $schema, $plugin_id ); // Lifecycle::create_tables()
Uninstaller::run( $wpdb, $schema, $plugin_id );      // own schema + the record
```

## Limits

- A released copy cannot be fixed from here: copies up to 2.1.38 do not read the record. The plugin has to ship a newer
  framework (Ozon Seller 2.0.2 bundles 2.1.37, schema revision 9, which lists every table that exists today).
- Anything else a newer copy starts storing outside the option family, the product meta families or a table has the same
  problem: keep new data inside the families the released uninstaller already removes.

## Related

- [../wiki/marketplace-admin.md](../wiki/marketplace-admin.md) — «Persistence as built»
- [lifecycle-install-upgrade-detection](lifecycle-install-upgrade-detection.md)
