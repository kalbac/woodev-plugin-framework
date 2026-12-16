# An ASCII column can make wpdb reject UTF-8 writes to the whole table

## What happens

The feed item table accepted ASCII updates during #2335 testing. A refresh with a Russian validation message or item text then failed with “Could not perform query because it contains invalid data”, before MySQL ran the update.

## Root cause

WordPress checks the text of non-ASCII writes. `wpdb::get_table_charset()` looks across the table's column character sets and can return `ascii` for a mixture such as `ascii` and `utf8mb4`. Its query validation strips non-ASCII bytes and rejects the query when that would change it. The failure can affect an update of a different column.

## Fix

Use one Unicode character set across a table that stores text. Keep identifier syntax narrow in the application and use a binary collation in that same character set when a byte-sensitive comparison matters.

```sql
-- ❌ Adding this to the existing utf8mb4 feed item table can block writes of Russian text.
asset_revision varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT ''

-- ✅ Use the existing character set for its hex identifier and keep a byte-sensitive collation.
asset_revision varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''
```

## Related

- [Catalogue asset references](../wiki/marketplace-admin.md#generated-item-assets-2335)
- [Feed schema](../../woodev/marketplace/data/class-schema.php)
