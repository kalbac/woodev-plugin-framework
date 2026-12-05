# Gotcha: [api/error-boundary] A refusal sent as 5xx can reach the browser with a replaced body, and `apiFetch` hides the status

**Discovered:** card #1979 (27.11.2026), seen on a shop behind a bot filter.

## What happens

The orders page showed only «Не удалось выполнить действие.» although the server sends the carrier's reason in every
branch. The replacement of the body on the way was not measured; it is the only path found that leaves the answer
without a `message`.

## Root cause

- An ordinary carrier refusal was answered `502`. That is a gateway status: reverse proxies and bot filters in front of
  a shop may replace the body of a 5xx with their own.
- With the default `parse: true`, `apiFetch` rejects with the parsed body only. The HTTP status is lost, so the client
  cannot say that the answer was not the plugin's. A non-JSON body becomes the generic «The response is not a valid
  JSON response.».
- With `parse: false` it rejects with the raw `Response`, but then it no longer renews an expired nonce: the check
  reads `error.code`, which a `Response` does not have.

## Fix

```php
// ❌ the carrier said no, answered as a broken gateway
return new \WP_Error( 'my_carrier_refused', $reason, [ 'status' => 502 ] );

// ✅ a 4xx for a refusal; 502 only when the call threw or answered nothing usable
return new \WP_Error( 'my_carrier_refused', $reason, [ 'status' => Orders_Controller::CARRIER_REFUSAL_STATUS ] );
```

On the client there is **one implementation**, `src/components/foreign-answer.ts` (#2067). A React screen registers its
middleware once in the bundle's entry, scoped to its own routes (`src/marketplace-admin/index.tsx`,
`src/shipping-orders-page/index.tsx`):

```ts
apiFetch.use( nameForeignAnswers( /woodev\/v1\/shipping\/orders/ ) );
```

Requests then stay ordinary `apiFetch()` calls: the middleware reads the answer raw, names the status of a replaced one,
and `apiFetch` still renews an expired nonce. It leaves a `parse: false` request alone, so a raw request (a PDF
download) passes `readFailure` / `readAnswer` itself (`getDocument()` in `src/shipping-orders-page/rest.ts`). An answer
counts as the plugin's only with a `message` **and** a numeric `data.status`: give every `WP_Error` of such a route a
`status`, or its sentence is replaced by this one.

## Not every answer without a message was replaced (#2076)

`admin-ajax.php` refuses with a bare body of its own: `0` (nobody is signed in, or the action is not registered; HTTP 400)
and `-1` (`check_ajax_referer()` refused the nonce; HTTP 403). A script on `admin-ajax.php` must tell these apart before
it blames a proxy, matching **the body and the status together** (a 503 with `0` or a 502 with `-1` is not WordPress's): the marketplace scripts write `Foreign_Answer_Text::stale_session()` for them and
`Foreign_Answer_Text::template()` for everything else. REST routes never answer so (an expired nonce is a REST error with
a message), so `foreign-answer.ts` needs no such branch.

## Related

- [a-carrier-refusal-is-not-an-api-exception](a-carrier-refusal-is-not-an-api-exception.md) — where a refusal is told from a failure on the carrier side
- [wordpress-api-fetch-appends-locale-user-so-a-strict-query-validator-rejects-every-call](wordpress-api-fetch-appends-locale-user-so-a-strict-query-validator-rejects-every-call.md) — another `apiFetch` default
