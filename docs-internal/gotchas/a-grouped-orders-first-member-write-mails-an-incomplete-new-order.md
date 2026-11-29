# Gotcha: [woocommerce/orders] — A grouped cart written member-by-member mails «New order» with one item of many

**Namespace:** woocommerce/orders · **Discovered:** 2026-11-30, card [#2081](https://github.com/kalbac/woodev-plugin-framework/issues/2081)

## What happens

A marketplace of grouped orders (Wildberries: one cart, several assembly orders) polls a cart of three units and writes them one
by one with `Order_Writer::upsert_member()`. The merchant gets ONE «New order» e-mail, and it lists ONE item of the three
(measured on Real-WordPress, Wildberries Seller on framework 2.1.29, 28.11.2026). The other two items reach the order silently.

## Root cause

The first `upsert_member()` of a new cart creates the WooCommerce order inert (`pending`), then `Registry_Order_Writer::write()`
gives it its first real status in the SAME call (`$created` branch) — and `Wc_Order_Store::save_changes()` writes the lines,
sets the status and saves, so WooCommerce's `pending → processing` notification fires with exactly the lines that one call's
folded DTO carried: the first member's alone. Every later member updates the lines with no status change (`status_changed()` is
false, #1920), so no further «New order» goes out. The store is not at fault — within one `update()` the lines are written before
the status; the batch boundary is what the per-member call cannot know.

## Fix

Write the whole group a poll brought in ONE call — `Group_Order_Writer::upsert_members()` (optional interface, framework 2.1.30):
one claim, every member folded, the status given once after all lines are in.

```php
// ❌ Wrong: a new cart takes its status on the first unit; «New order» lists one item of many.
foreach ( $writes as $member ) {
	$this->writer->upsert_member( $member, new Status_Map() );
}

// ✅ Correct: the whole poll of the group in one claim; the e-mail sees every line.
// The interface is OPTIONAL — a released plugin must keep working against an older framework.
if ( $this->writer instanceof Group_Order_Writer ) {
	$this->writer->upsert_members( $writes, new Status_Map() );
} else {
	foreach ( $writes as $member ) {
		$this->writer->upsert_member( $member, new Status_Map() );
	}
}
```

`upsert_member()` itself is unchanged in behaviour (it is a batch of one): a single-member group still takes its status at once,
and the per-member contract released plugins rely on stands. Do NOT «fix» this by deferring the status inside `upsert_member()` —
a lone member would then never take its status, and stock timing with it.

## Related

- [class-registry-order-writer.php](../../woodev/marketplace/orders/class-registry-order-writer.php) — `upsert_members()` folds the batch under one claim; `write()` gives the first status
- [interface-group-order-writer.php](../../woodev/marketplace/orders/interface-group-order-writer.php) — the optional contract a grouped-order plugin checks with `instanceof`
- [a-call-scoped-filter-cannot-mute-a-deferred-woocommerce-email](a-call-scoped-filter-cannot-mute-a-deferred-woocommerce-email.md) — the other half of «New order» timing: muting it around a save does not work
- [woocommerce-email-recipient-filter-is-not-a-sent-signal](woocommerce-email-recipient-filter-is-not-a-sent-signal.md) — counting what WooCommerce actually sent
- [#1920](https://github.com/kalbac/woodev-plugin-framework/issues/1920) — why a repeated identical status does not re-mail: the status follows a real posting transition
