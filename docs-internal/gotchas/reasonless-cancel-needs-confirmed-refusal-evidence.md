# Reasonless cancel retries need confirmed refusal evidence

**Namespace:** `[framework/contracts]`
**Discovered:** 2026-12-27 (#2397), Avito AP12 offline replay.

The order table and the order screen can both cancel the same posting. If the first response
is lost, the order may still look open even when the marketplace has applied the cancellation.
An earlier replay retried only after the canonical cancelled state had already arrived. It missed
the second write during the interval before that observation.

## ❌ Wrong

Use the same status for a classified refusal and a lost response, then infer a refusal from
the next open order snapshot.

```php
if ( $confirmed_refusal || $outcome_unknown ) {
	throw new Cancel_Refused( $message, 502 );
}
```

## ✅ Correct

Use separate outcomes at the adapter boundary. The framework persists the attempt before sending
and lets a confirmed refusal release it. On acceptance or uncertainty, the existing refresh provides
the canonical terminal state. An open snapshot or elapsed time supplies no proof of a failed write.

```php
if ( $confirmed_refusal ) {
	throw new Cancel_Refused( $message, 422 );
}
if ( $outcome_unknown ) {
	throw new Cancel_Refused( $message, 502 );
}
```

## Related

- [Reasonless cancellation receipts](../wiki/marketplace-admin.md#reasonless-cancellation-receipts-2397)
- [Avito AP12 design](../specs/2026-11-30-avito-plugin-design.md#136-orders-of-the-sellers-own-delivery-dbs--owner-q4)
