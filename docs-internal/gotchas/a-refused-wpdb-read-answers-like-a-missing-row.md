# Gotcha: [framework/marketplace-read] — a refused `wpdb` read answers like a missing row
> Tags: framework/marketplace-read, php/wpdb | Cards: #2050, #2088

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

## Related

- [get-option-turns-a-failed-select-into-the-default-and-caches-it](get-option-turns-a-failed-select-into-the-default-and-caches-it.md)
- [wc-get-order-answers-false-for-a-deleted-order-and-for-a-failed-read](wc-get-order-answers-false-for-a-deleted-order-and-for-a-failed-read.md)
- [../gotcha-index/framework.md](../gotcha-index/framework.md)
