# woodev.ru `edd-api/v2` products carry only the post meta the site adds

**Topic:** `[licensing/*]` · Discovered s21 (2026-06-18), OB-7 plugins-page polish · state re-measured
05.12.2026 (#809).

## Problem

Stock EDD returns a **fixed** structure per product (`info`, `pricing`, `licensing`) with no
arbitrary post meta, and ignores `?fields=meta`. A field the «Плагины» catalogue needs exists only if
woodev.ru (`woodev-core`, a separate repo) adds it to the payload.

Live `https://woodev.ru/edd-api/v2/products/?number=-1`, 05.12.2026, 10 products:

| Field | State |
|-------|-------|
| `info._coming_soon` | arrives; the flagged products are hidden |
| `info._product_icon` | arrives on every shown product |
| top-level `rating` | **missing on every product**, although product pages show reviews |

The store side added the first two in s22. Beru.ru and GOODS.ru, listed in s21 as discontinued but
still published, are no longer in the response.

## ✅ Correct

- **Framework side:** nothing to change. `normalize_product()` already reads all three fields, so
  stars appear once the site sends the rating and the catalogue transient (one week) expires.
- **Store side (woodev.ru, handed to `bot:Woodev`, #809):** every `products[]` item, also for
  `?product=ID`, must carry `rating` **at the top level** (beside `info`, not inside it): an integer
  0–100, the average of approved reviews × 20. It may be omitted for a product without reviews.
- **Cause: unverified.** The s23 hypothesis is that the theme's `woodev_get_review_data()` relies on
  the global `$post`, which an API request does not set. A rig repro was inconclusive.
- Before saying a store field is absent or present, query the live endpoint: the store changes
  without a commit in this repo.

## Related

- `woodev/rest-api/controllers/class-rest-api-extensions.php` — `normalize_product()`
- `docs-internal/archive/specs/2026-06-18-plugins-page-ob7-redesign-design.md` §8a — the store-side dependency
- [edd-sl-get-version-serialized-sections](edd-sl-get-version-serialized-sections.md) — another EDD wire-shape gotcha
