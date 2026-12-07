# Gotcha: [perf/labels] — An exact label set can hide behind newer single labels

> Discovered: 2026-12-07, bot task #2273. Measured in the MacBook unit suite.

## What happens

A stored document for 100 orders disappears from a bulk lookup after more than 300 newer single labels for those same
orders. The bulk action requests the set again even though its combined file is still stored.

## Root cause

The row-state reader asks for documents naming **any** key, newest first, with `LIMIT 300`. That is enough to find a row's
newest label, but not to find an older document covering exactly a selected set. Supersets can also fill an entire batch.

## Fix

❌ Search only the row-state batch for the exact set:

```php
$documents = $this->recent_documents( $account_id, $keys ); // Any key, newest 300.
```

✅ Require **all** selected keys in SQL for an exact lookup, and continue by the last document id if a full batch contains
only supersets. Keep each batch bounded. `Site_Orders_Labels::covering( $account_id, $keys, true )` does this; row actions
keep the covering-document behavior with the default `false`.

The regression tests find a 100-key set behind 400 newer single labels in **one query**, and find an exact set behind 305
newer supersets in **two queries**. The query count is per batch, never per selected order.

## Related

- [../gotcha-index/perf.md](../gotcha-index/perf.md) — query and payload traps
- [../../woodev/marketplace/admin/pages/orders/class-site-orders-labels.php](../../woodev/marketplace/admin/pages/orders/class-site-orders-labels.php) — lookup and pagination
- [../../tests/unit/Marketplace/Admin/Orders/SiteOrdersProviderTest.php](../../tests/unit/Marketplace/Admin/Orders/SiteOrdersProviderTest.php) — exact-set and row-download regressions
