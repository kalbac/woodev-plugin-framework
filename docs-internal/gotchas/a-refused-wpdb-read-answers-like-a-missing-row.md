# Gotcha: [framework/marketplace-read] — a refused `wpdb` read answers like a missing row
> Tags: framework/marketplace-read, php/wpdb | Cards: #2050, #2088, #2111

## What happens

A transient database error while a marketplace order is accounted. The lookup answers `null`, the caller reads «this line
sells no product of ours», takes nothing, and marks the order finished. No retry, no log line: the stock stays wrong. The
same `null` skips the resend of a cancelled unit's stock.

## Root cause

`$wpdb->get_row()`, `get_var()` and `get_results()` do not throw. A failed statement returns `null` or `[]`, exactly what an
empty table returns. Only `$wpdb->last_error` differs, and the next statement clears it.

## Fix

❌ Take the answer at its word:

```php
$row = $this->db->get_row( $sql, 'ARRAY_A' );

return is_array( $row ) ? $this->record_of( $row ) : null; // a refused read == «no link»
```

✅ Check `last_error` right after the read and throw, where «nothing there» would finish or delete something:

```php
$row = $this->db->get_row( $sql, 'ARRAY_A' );

if ( '' !== (string) $this->db->last_error ) {
	throw Persistence_Exception::read( 'a product link', (string) $this->db->last_error );
}
```

Then walk every caller of the method that now throws. A background job usually retries; a render hook, an AJAX answer or a
method reached from `woocommerce_*` hooks turns the exception into a fatal unless it is caught there.

Walk the catches too. A generic `catch ( \Throwable )` that prints `$e->getMessage()` now puts `wpdb::last_error` on a
merchant screen: print `Persistence_Exception::reason_for_merchant( $e )` there and log the failure itself.

**A released plugin may call the same method.** Plugins bundle old framework copies but run the newest one loaded, so a
method that starts throwing also throws into their code. Grep the released plugins for it. `offers_of_product()` is asked
by the Ozon Seller buy button on the shop's product page without a catch: it keeps answering `[]`, and the framework asks
`offers_of_product_or_fail()` (#2111).

**Catching is not enough where nothing repeats the work.** A WooCommerce stock hook that only logs the refusal loses the
change until the next one: queue a job that records the present state (`Retry_Stock_Runner`).

**A refused write in a hook is different from a refused read.** A hook that fires inside a stock transaction
(`wc_update_product_stock()` in the accounting) must not swallow it: a deadlock rolls the whole transaction back, the
statements after it run in autocommit and `COMMIT` succeeds. Rethrow while `Stock_Transaction::is_running()` (#2113).

**Read `last_error` before the next statement.** A "did another writer insert it?" read after a failed insert clears it,
and the exception then logs no reason.

## Related

- [get-option-turns-a-failed-select-into-the-default-and-caches-it](get-option-turns-a-failed-select-into-the-default-and-caches-it.md)
- [wc-get-order-answers-false-for-a-deleted-order-and-for-a-failed-read](wc-get-order-answers-false-for-a-deleted-order-and-for-a-failed-read.md)
- [../gotcha-index/framework.md](../gotcha-index/framework.md)
