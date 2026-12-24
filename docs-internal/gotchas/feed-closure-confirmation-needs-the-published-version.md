# Feed closure confirmation needs the published version

## Root cause

A position can return and be withdrawn again before the marketplace delivers an
observation for its first closure. That observation can arrive after the second
publication. Detaching a link can also advance its stored offer version while
the existing cleanup clock keeps running. The cleanup clock therefore cannot
establish publication of a particular version.

## ❌ Wrong

```php
$gateway->confirm_feed_closure( $account_id, $article, $listing_id, $observed_at );
```

This call safely leaves the snapshot pending. Adding the offer version read at
processing time would falsely bind old evidence to the latest row.

## ✅ Correct

```php
$gateway->confirm_feed_closure( $account_id, $article, $listing_id, $observed_at, $published_closure_version );
```

Capture the version through `feed_published_closure()` when establishing the
publication correlation. The store checks both supplied identifiers, the
expected version and the publication proof in the same update. A rejected
observation leaves the closure available.

## Related

- [Marketplace adapter contract](../wiki/marketplace-admin.md#confirming-a-published-closure-2388)
