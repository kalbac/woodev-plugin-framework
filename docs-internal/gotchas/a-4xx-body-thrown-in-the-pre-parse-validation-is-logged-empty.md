# Gotcha: [api/logging] — A 4xx body thrown in `do_pre_parse_response_validation()` is logged empty

> Tags: api, logging, response-validation | Session: s202 (card #1509, workaround in woodev-vkredit)

## What happens

When a plugin API class throws from `do_pre_parse_response_validation()` on a 4xx answer, the request/response log shows the
response with an empty body. The bank's refusal reason — the one thing support needs — is lost.

## Root cause

`Woodev_API_Base::get_sanitized_response_body()` logs only a response that was successfully parsed. A body rejected before
parsing never reaches it.

## Fix

❌ **Wrong** — debug a refusal from the framework log alone.

✅ **Correct** — from framework 2.1.28 (#1509) `get_sanitized_response_body()` logs the raw rejected body run through
`redact_secret_request_body()` when no response was parsed, so no override is needed. Secret-named keys are masked,
and so are the request's own secret values wherever the refusal echoes them (`get_known_secret_values()`, a literal scrub
also inside JSON strings). Buyer personal data (e-mail, phone) echoed in a free-text refusal is NOT masked. Plugins on an older
framework still need the override from woodev-vkredit#36, which masks those too, until they update.

From 2.1.30 (#2069) the literal scrub also reads secret-named fields out of a **form-encoded** request body (CDEK's OAuth
token request is `application/x-www-form-urlencoded`, not JSON, so `json_decode()` alone missed its `client_secret`) and
decodes a **Basic** credential into its `login:password` and password (Russian Post's user key is `Basic base64(login:password)`;
the password travels only as base64, so a scrub knowing just the encoded blob never matched an echoed raw password). The
header DISPLAY is unchanged — `Authorization: Basic …` keeps its scheme-preserving partial mask, pinned by tests.

Three things the first #2069 patch missed (critic, PR #2083), all fixed in 2.1.30:

- ❌ **Scrubbing only the unparsed branch.** The released delivery clients refuse an HTTP error in
  `do_post_parse_response_validation()`, so the response IS parsed and its echo reached the log. ✅ The literal scrub runs on
  parsed and unparsed bodies alike; test a refusal through `handle_response()`, not only with a seeded raw body.
- ❌ **Searching for the decoded value only.** An echoed form field is URL-encoded (`%20` or `+`), a reversible full copy.
  ✅ Every known value is also matched `rawurlencode()`d and `urlencode()`d.
- ❌ **`str_replace()` over the serialized JSON.** A Basic password `false` or `error` broke the document or renamed a key.
  ✅ Only string values of the decoded tree are rewritten; keys, numbers, booleans and nulls stay — so a credential echoed
  as a key or a bare number is NOT masked.

## Related

- [api layer topic](../gotcha-index/api.md) — neighbouring API gotchas
- [Hosted payment notifications (plugin-author traps)](../../.ai/skills/woodev-plugin-core/traps.md#hosted-payment-notifications)
