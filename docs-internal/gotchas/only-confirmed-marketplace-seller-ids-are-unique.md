# Gotcha: [framework/contracts] — Only confirmed marketplace seller IDs are unique

> Tags: marketplace, database, accounts | Issue: #2321

## What happens

Adding a unique index on `seller_id` alone refuses legacy data that has the same seller ID on multiple accounts.
The notification reader accepts a seller-based route only when that lookup finds exactly one account.

## Root cause

The legacy field can contain ambiguous identifiers. A successful authenticated credential check makes a stronger
claim that the database must enforce even when two saves look up the seller before either saves it.

## Fix

❌ A key on the seller ID alone applies to historical data too.

```sql
UNIQUE KEY seller_id (seller_id)
```

✅ Keep the confirmation flag nullable for legacy rows. Set it to `1` in the statement that stores the confirmed
seller ID and tested credentials. The composite unique key permits historical rows with a null flag and serializes
competing confirmed claims.

```sql
seller_confirmed tinyint(1) NULL DEFAULT NULL,
UNIQUE KEY confirmed_seller (seller_id,seller_confirmed)
```

## Related

- [Avito AP1 seller identity requirement](../specs/2026-11-30-avito-plugin-design.md#16-plugin-parts)
