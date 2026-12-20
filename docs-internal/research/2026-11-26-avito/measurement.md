# Avito owner-profile measurements

## Initial read-only probe (28.11.2026)

Question: can the plugin **detect** that a seller lacks access to a method from the answer alone, and what do the
answers say about `client_credentials`, token lifetime and rate limits? Source of the claims: the probe below, the
[API map](api-map.md) and [spec input](spec-input.md) for the open question Q-2.

### Method and limits of the probe

- One owner profile (a real Avito account, not a test account), one moment: 28.11.2026.
- **Read-only.** Only `GET` requests and the `client_credentials` `POST /token`. No business write was sent: no feed
  upload, no price, stock, item or order action, no message, no paid service. The stock read is documented only as
  `POST /stock-management/1/info`, so it is **not** measured (see the table). The price-update and messenger paths
  were not called.
- 23 HTTP requests in three short passes, 1.5 s apart. Three tokens were issued (one per pass). No `429` was seen.
- Profile identifiers, listing identifiers, titles, URLs, addresses, phones and e-mails were **not** recorded here;
  bodies were reduced to their shape (keys, counts, enum values) while the probe ran.

### Results by method

| # | Method | Status | What the answer says | Can the plugin detect missing access from it? |
|---|---|---|---|---|
| 1 | `POST /token` (client_credentials) | **200** | Token issued; `expires_in` = **86 400 s (24 h)**; `token_type` Bearer; no `scope` field in the answer; no refresh token (as documented). | Not as a tariff check. The token is issued without any tariff or subscription check on this profile, so "a token exists" proves nothing about items, autoload or orders. |
| 2 | `GET /core/v1/accounts/self` | **200** | The profile is readable with the token: id, name, e-mail, phones, profile link (values not recorded). | Yes for "the key works": a 200 here is a sound health check and gives the `user_id` that the item-info path needs. |
| 3 | `GET /core/v1/items` (default filter) | **200, 0 items** | Empty list. | **No, not by itself.** The default filter hides `old` listings: see row 3a. An empty answer is not evidence of "no listings" or "no access". |
| 3a | `GET /core/v1/items?status=…` for `active`, `old`, `removed`, `blocked`, `rejected` | 200 each; `active` 0, **`old` 5**, the rest 0 | Five expired listings exist on the profile. Each row carries `id`, `title`, `price`, `status`, `category`, `url`, `address`. | Partly. The plugin must query each status it cares about; a 200 with an empty list under the default filter means "this filter is empty", not "no access". |
| 4 | `GET /core/v1/accounts/{user_id}/items/{item_id}/` (one `old` listing) | **200** | Returns `status` (`old`), `start_time`, `finish_time`, `vas` (empty list here), `url`. | Yes for a known id: a 200 with the item is a clear "readable". A refusal would show as a status here; not seen. |
| 5 | `GET /autoload/v2/profile` | **403** | Body `{"error":{"message":"Получение профиля недоступно."}}` ("Retrieving the profile is unavailable."). No code, no reason. | **Yes as a refusal, no as a cause.** The 403 is clearly "autoload profile not available to this account", but the same answer could mean no subscription, no profile yet, or a wrong account type. Only consistent with the docs' claim that autoload needs «Расширенная»; not proof of it. |
| 6 | `GET /autoload/v4/uploads` | **401** | Body `{"error":{"code":401,"message":"Forbidden"}}`. | **Yes as a refusal, but the status is misleading**: a 401 on one endpoint while the same token gets 200 on other endpoints. The plugin must not read 401 as "bad token". |
| 7 | `GET /autoload/v4/uploads/current` | **401** | Same body as row 6. | Same as row 6. The docs say `404` when there is no upload; here the answer is 401 before any question of "no upload" arises, so "no upload" and "no access" cannot be told apart. |
| 8 | `GET /autoload/v4/uploads/last_successful` | **401** | Same body as row 6. | Same as row 6. |
| 9 | `GET /autoload/v4/uploads/current/items` | **401** | Same body as row 6. | Same as row 6. |
| 10 | `GET /autoload/v4/uploads/last_successful/items` | **401** | Same body as row 6. | Same as row 6. The autoload report is therefore not readable on this profile at all. |
| 11 | `GET /autoload/v1/user-docs/tree` | **200** | Category tree (10 top-level categories, nested). | Not an access signal: this is documentation, readable without the subscription. Useful for the category step, not for detection. |
| 12 | `GET /order-management/1/orders?limit=5` | **403** | Body `{"code":403,"message":"API работает только с Авито Доставкой для бизнеса. Чтобы её включить, нужно указать реквизиты компании и настроить тариф. Подробнее: avito.ru/general/dostavka"}` ("The API works only with Avito Delivery for business. To enable it, company details are needed and the tariff must be set up."). | **Yes, and it names the cause in words.** Only one refusal of this method was seen. The body has a numeric `code` that repeats the status, so a plugin can show the message, but a code-based test is not possible. Matching the Russian text would be fragile. |
| 13 | `GET /tariff/info/1` | **404** | Body `{"errors":["Тариф не найден."]}` ("Tariff not found."). | **No.** The docs say this method is for transport and realty only; a goods seller gets 404 whatever the tariff. It says nothing about the goods tariff. |
| 14 | Stock read: `POST /stock-management/1/info` | **not measured** | The only stock read in the spec is a POST; the rule of this probe allows GET only. | Open. Q-2 stays open for stocks. A stock answer needs a separate, explicitly approved POST read. |
| 15 | Subscription info | **no endpoint** | Nothing in the spec states a goods seller's subscription (the API map §1.2 says the same). | Not possible from the API. |
| 16 | Messenger, orders detail, labels | **not called** | Reading chats exposes buyer messages; orders detail and labels are out of the read-only scope. | Open. |

#### Rate-limit headers seen

Only the `X-RateLimit-Limit` and `X-RateLimit-Remaining` headers were present (no `Retry-After` and no `429`):

| Method group | `X-RateLimit-Limit` | Notes |
|---|---|---|
| `GET /core/v1/items` | 25 / min | Remaining fell 25 → 18 over the three passes; matches the API map §2. |
| `GET /core/v1/accounts/{user_id}/items/{item_id}/` | 500 / min | As documented. |
| `GET /autoload/v4/…` (all six calls) | **10 / min** | Also sent on the 401 answers, so refusals count. Remaining fell 10 → 6 in the first pass. The API map gave no number for autoload reads. |
| `GET /order-management/1/orders` | 500 / min | Sent on the 403 answer. |
| `GET /tariff/info/1` | 100 / min | Sent on the 404 answer. |

The counters look separate per method group: between the items calls of the first and second pass (25 → 24) the autoload counter moved by five, and the items counter moved by one.

### Answers to the three questions

1. **client_credentials without a paid tariff or subscription.** On this profile the token request succeeds (200) and
   gives a 24-hour token. The probe cannot test a profile *without* a tariff: the only profile is the owner's, and its
   tariff and subscription state is not visible to the API. What the 200 does show is that the token step is not
   where access is refused: the refusals come per method (rows 5–13).
2. **Access detection per method.** Detectable as a refusal: autoload (403 on the profile, 401 on the reports),
   orders (403 with a readable cause). Not detectable as a cause: the autoload refusals, which carry no reason. Not
   detectable at all: the goods tariff (no endpoint), stock (not measured), and an empty items list (ambiguous with the
   default filter).
3. **Rate limits.** Above. The autoload reads are the tight ones (10 / min) and count refusals too.

### What this changes for the spec

- **Q-2 (can D1 be implemented: how does the plugin learn what a seller lacks?)** — partly answered. The plugin can
  learn that a *method* is refused, from the status and body of a read it has to make anyway. It cannot learn *why*
  from the autoload refusals, and it cannot read the tariff or the subscription. A "lacks access" state must be a
  per-method refusal flag with the merchant's text, not a tariff inference.
- **Autoload refusals (403/401) must not be read as a bad key.** The same token returned 200 on items and account. A
  plugin that treats 401 as "reconnect the key" would send merchants to the wrong fix.
- **Empty lists are not evidence.** The items list needs explicit status filters before a plugin decides "no listings".
- **The refusal texts are Russian and not stable.** Show them to the merchant; do not branch on their wording.

### Not checked in the initial probe

- A profile **without** a paid tariff or subscription, or a second profile. Only the owner's profile was probed, so the
  "refusal means no subscription" reading is an inference, not a measured pair.
- Stock reads (POST only, excluded by the GET-only rule), price, feed upload and report-by-id behaviour, order detail,
  labels, messenger.
- Whether the 401 on the autoload reports is a missing subscription or a missing upload history: the profile's
  feed state is unknown to the probe.
- Whether the 5 `old` listings came from autoload or from manual publishing; the probe did not check.

## M0b on the owner's profile (11.12.2026, #2090)

The owner confirmed the subscription and authorized the measurement.
The installed seller credentials issued two 24-hour bearer tokens, one per read pass. The API map and the
[published OpenAPI schema mirror](https://github.com/MissiaL/avito-api/blob/main/references/avito-api-openapi.json)
were the request references.
The token and stock-info POSTs are part of the read procedure. The order-list call checked access for M1 with
a one-row limit and a creation cutoff at the time of the request. Avito refused it before returning any orders.

### Baseline and write record

| Surface | Observed baseline |
|---|---|
| Cabinet | Owner confirmed the subscription. API access was measured separately. The goods tariff call returned 404, and the subscription and tariff settings were not independently verified in the cabinet. |
| Wallet | Both reads returned 200. The real and bonus wallet amounts were equal across the second read pass. This endpoint reports wallet amounts, not the tariff advance or its transaction history. |
| Listings | Explicit filters returned zero active listings. One expired listing's detail was readable and showed no attached paid services. No listing was selected for a write. |
| Autoload profile | 403 on both passes. Enabled state, existing feed links, agreement and schedule could not be read, so there was no restorable profile snapshot. |
| Assigned HTTPS fixture | 200 over HTTPS. The XML had an `Ads` root and zero `Ad` children. No upload or file change was attempted. |

**Write journal: empty.** With an unreadable autoload profile, adding a feed or a schedule could alter settings we
could not restore. With zero active listings and no verified test publication route, price and stock changes would
have targeted existing listings without a verified rollback. The fixture was left in place for a later attempt.
**Measurement spend: 0 RUB.** This read pass created no listings and required no restoration.

Before any later write, obtain a readable profile and retain its enabled state, settings, complete feed list and
schedule. Verify the approved fixture route, save the original file byte for byte, and establish the test listings'
baseline price, stock, availability and paid options. Use real saleable products under Avito's rules or an
Avito-approved test method. Write down each intended mutation, what may be charged and what remains before sending
it, and obtain the run-specific approval for `POST /autoload/v1/upload` if that method is needed. Close only the
test listings, restore the baseline profile and file through their verified routes, and read the results back.
The PHP/REST and deliberate 404/500/timeout cases need approved test endpoints that can produce those responses.
The two-feed cases need two controlled test feeds. The assigned static fixture provides only one file.

### Live reads

The [sanitized response fixture](m0b-read-shapes.json) records observed statuses, body shapes and numeric limits.

| Method | HTTP | Observation |
|---|---|---|
| `POST /token` and `GET /core/v1/accounts/self` | 200 | Both tokens worked on the account read. Lifetime was 86,400 seconds. No numeric token limit was advertised in the captured headers. |
| `GET /core/v1/items` and one own listing detail | 200 | All five explicit status filters and one expired listing detail were readable. Limits were 25/min and 500/min respectively. |
| `GET /tariff/info/1` | 404 | An errors array came back, consistent with the earlier goods-profile result. |
| `GET /autoload/v2/profile` | 403 | Same profile-unavailable message as November. It gives no cause. |
| `GET /autoload/v4/uploads` and the four current/last-successful summary and item reads | 401 each | `Forbidden` with numeric code 401. The limit was 10/min and remaining fell from 10 to 6 across the five reads. No report contents were returned. |
| `GET /autoload/v1/user-docs/tree` | 200 | The public category documentation read still succeeded while the private autoload reads were refused. |
| `POST /stock-management/1/info` | 200 | One real ID from the expired cohort, with `strong_consistency: true`, returned **exactly `{}`**, with no `stocks` field. Limit 100/min. There was no active listing to use as a positive control. |
| `GET /order-management/1/orders` | 403 | Same business-delivery refusal as November. Limit 500/min. The M1 access check yielded no order data. |

The valid token still received endpoint-specific autoload and business-delivery refusals after the owner confirmed
setup. The responses cannot establish why. A stock HTTP 200 on this expired listing proves that the request was
accepted. It supplies neither a quantity nor evidence that a stock-capable listing can be read or written on this
profile. Treat the absent `stocks` field as missing data for the requested ID.

### Manual mode and the empty-URL control (11.12.2026)

The owner saw «Загрузка вручную» in Avito Pro. Autoload showed zero listings and zero published, failed,
or pending. The menu offered «Перейти на загрузку по ссылке», «Проверить файл», and manual setup. The owner
then opened the URL form. It offered HTTP(S), up to five file links, an hourly fetch by default, and
optional report email. This is a cabinet observation. The [earlier reference](api-map.md#31-connection-and-delivery-of-the-file)
listed three links, and this trial used just one, so the API's multi-feed limit remains unverified.

The owner confirmed saving the assigned empty HTTPS XML as the sole URL, without a custom schedule or report
email. The coordinator verified the file immediately before save. It returned valid `Ads` XML with zero children.
The [sanitized response fixture](m0b-read-shapes.json) includes the follow-up.

| Pass | Account | Profile | v4 history | v4 current summary / items |
|---|---|---|---|---|
| Before URL save confirmation | 200 | 403, same profile-unavailable response | 401, same `Forbidden` | — |
| After the owner's URL save | 200 | **200**, enabled, one feed, one schedule entry | **200**, one sampled `Url` report in `error` | — |
| Bounded diagnostic after that read | — | — | — | 404 / 404; no stable diagnostic from these endpoints |

Each pass used a fresh bearer token. The paired profile and history results show that API access became readable
after the URL was saved on this profile. The history proves Avito recorded a URL load in error. It leaves receipt of
the XML bytes, processing of an empty file, and the cause of the error unverified. The worker made no changes
to settings, the file, listings, or billing and never called the upload trigger. This control used zero ads
and incurred no known charge. Balance verification was outside this pass. The coordinator asked the owner
to restore manual mode after the diagnostic. Restoration was pending when this pass was recorded.

The owner later reported that Avito Pro offered no visible switch back to manual mode. He began removing
only the sole empty test URL. The later API read saw that URL still configured as the only feed.

A separate screenshot of the **public XML v3 format checker** showed zero ads and a format error about
missing elements, with a receipt dated **09.12.2026**. The private API history observation above was on
**11.12.2026**. This dated checker screenshot supplies no diagnostic for the live `Url` report.

Avito's [autoload instructions](https://www.avito.ru/autoload/documentation), recorded in the API map, distinguish
manual file upload and scheduled downloads by URL. The [mirrored Avito OpenAPI](https://github.com/MissiaL/avito-api/blob/main/references/avito-api-openapi.json)
documents the profile read, the write schema for feed settings and initial agreement, and the upload trigger's
dependence on the saved URL. It describes profile 403 as access denied and 404 as profile missing. Neither source
documents manual mode as the cause of 403/401 or describes a separate API activation switch. The positive
control is evidence for this cabinet and credential after the owner's URL setup.

### One-row draft for the public format checker

The [one-row XML](m0b-headphones-format-check.xml) is a synthetic example for the `nausniki` leaf.
Avito's documented category tree and
[`GET /autoload/v1/user-docs/node/nausniki/fields`](https://api.avito.ru/autoload/v1/user-docs/node/nausniki/fields)
returned 200. The field content confirms `Category=Аудио и видео`, `GoodsType=Наушники`,
`AdType=Продаю своё` and `Condition=Б/у`. The required `CountryExpedition=Россия` value is present
in the [official country dictionary](https://avito.ru/web/1/catalogs/content/feed/strany_proishozhdeniya_tovara.xml).
The other required slots are `Id`, location (`Address` or both coordinate fields), `Title`, `Description`,
`Price` and `Images`. No wholesale dependency applies. The optional `ListingFee` defaults to `Package`.

The draft uses illustrative coordinates and a direct [public CC0 product photo](https://commons.wikimedia.org/wiki/File:Porta_Pro_Koss_Headphones.jpg).
The photo URL returned HTTP 200 and a JPEG under 25 MB. The file passed local XML structure and field checks.
Avito checker acceptance of this one-row draft is unverified. Real publication requires a stable merchant item ID, truthful saleable
goods and condition, the actual offer type, origin, price, location and product images, plus any applicable
delivery, documentation, and tariff requirements.

1. Open the public [«Проверка XML-файла»](https://autoload.avito.ru/format/xmlcheck/) page.
2. Select «Из файла» and choose `m0b-headphones-format-check.xml` from disk. If the checker waits for a
   separate action, click «Проверить» on that page.
3. Check that the receipt is fresh, the report considered one ad, and the per-ad result matches
   `m0b-format-headphones-01`. Record the overall status and the field or error code for each warning or
   error. This check ends at the format report. Keep the synthetic file out of Avito Pro's Autoload forms.

### Scheduler stop preflight (11.12.2026)

The owner delegated the remaining cabinet work. Two fresh `GET /autoload/v2/profile` reads returned 200,
`autoload_enabled=true`, and exactly one configured URL. Both reads matched that URL byte for byte against the
assigned HTTPS test fixture. It returned 200 with an `Ads` root and zero children. Explicit active-listing reads
returned 200 with zero resources. The profile had one all-hours, all-weekdays schedule entry and no report email.

The proposed reversible write was one `POST /autoload/v2/profile` with `autoload_enabled=false` and the
existing feed, schedule and email preserved. Its intended effect was to stop future scheduled loads without
starting a load, changing listings or incurring a placement charge. The inverse would use the same validated
request with `autoload_enabled=true`, subject to separate authorization.

**No profile write was sent.** The [Avito OpenAPI mirror](https://github.com/MissiaL/avito-api/blob/main/references/avito-api-openapi.json)
documents the live `GET` value of `report_email=null`, while `UpsertProfileInV2` requires a string for the
same field. It supplies no documented encoding that preserves an unset email on update. The live read also
contains a boolean `allow_pay_over_limit`, which the write schema does not describe. The effect of omitting
that setting on an update is unverified. These gaps prevent a documented round trip that preserves the
existing settings. No documented manual-mode switch, zero-feed transition with proven preservation, or
validation-only API was found in the Autoload operations. The synthetic fixture remains local.

On 11.12.2026 the scheduler was enabled with the single empty test URL. The worker made no changes to
listings, settings, billing or hosting. The access comparison, one-row draft and preflight were recorded in
[PR #2314](https://github.com/kalbac/woodev-plugin-framework/pull/2314).

### Scheduler stop readback (15.12.2026)

The owner disabled scheduled autoload in Avito Pro. The follow-up `GET /autoload/v2/profile` returned HTTP 200
with `autoload_enabled=false`, one feed and one schedule entry still recorded. This confirms the scheduler stop
on this profile. Full restoration to the original manual mode and removal of the test URL remain unverified.
The [sanitized response fixture](m0b-read-shapes.json) records the readback separately from the preflight.

### Two-row public format check (15.12.2026)

The owner submitted two versions of a synthetic headphones file through the standalone
[Avito XML v3 checker](https://autoload.avito.ru/format/xmlcheck/) using «Из файла». Both receipts show
two rows checked. Times below are local as displayed by the checker.

| Version | Receipt time | Overall status | Per-row messages |
|---|---|---|---|
| v1 | 12:19:35 | «XML не полностью соответствует формату» | Orange messages inferred `Vendor=Sony` for Sony MDR-CD580 and `Vendor=KOSS` and `Model=Porta Pro` for Koss Porta Pro. Both rows also had an informational condition message. |
| [v2](avito-m0b-manual-v2.xml) | 13:24:10 | «XML соответствует формату» | Both rows showed only the informational inferred condition «Отличное». |

The exact v2 fixture supplies those three inferred values explicitly and preserves the two synthetic IDs and
`Condition=Б/у` on both rows. It leaves the Sony model field unset. The earlier 09.12.2026 zero-row checker
receipt and the 11.12.2026 API `Url` report remain separate observations.

The v2 result establishes format acceptance for this file. The checker excludes photo verification and leaves
live import, publication, billing, stock and price behavior to later trials. The two-row fixture and the earlier
scheduler readback were recorded in [PR #2317](https://github.com/kalbac/woodev-plugin-framework/pull/2317).

### Scheduled URL trial and publication (15.12.2026)

The owner authorized replacing the existing test fixture with the exact checker-approved v2 file and enabled
scheduled autoload for that saved link. The HTTPS check returned HTTP 200 with the expected file digest and
`Last-Modified` at **12:08:59 UTC**. The first matching v4 `Url` report started at **12:19:02 UTC (15:19:02 MSK)**.
The current summary matched the history entry and its filtered items contained both exact synthetic file IDs.
This establishes scheduled ingestion of the two test rows. The interval of 10 minutes and 3 seconds is from
the fixture's modification timestamp to the report start. Downloader requests were unlogged, so the exact fetch
time, headers, byte count and transport details remain unverified. The trial used the saved schedule.

| Observation | Matching report and test rows |
|---|---|
| 12:21 UTC API read | History and current summary showed `processing`. Current items returned 200 with both rows and informational code `1504`. Neither file ID mapped to a listing, the profile had zero active listings, and the last-successful summary and items returned 404. The older sampled `Url` reports were in `error`. |
| 15:24–15:25 MSK owner receipts | Both test rows were published, with activation around 15:22 MSK. The cabinet showed two publications, zero listing errors and zero paid services. The report as a whole was still processing. |
| Post-publication and 12:40 UTC API reads | The exact rows were `active` and their two distinct mappings agreed in both directions. Each row carried codes `2303`, `3002` and `1504` (one warning and two informational messages). The same overall report still showed `processing` at the last read. A settled report result and time remain unverified. |

The cabinet showed **1498 of 1500** included category placements remaining after the two publications. The
observed wallet cash and bonus balances stayed unchanged within the read passes. Wallet operations history
returned HTTP 200 with zero entries for **12:08:59–12:40:47 UTC**. This measures the included slots and the
wallet window. Tariff-advance, per-view and later charges remain outside that evidence.

### Scheduler stop, direct price and stock readback (15.12.2026)

The owner's 15:38 MSK receipt showed «Загрузка по ссылке остановлена» while both test listings were published.
At 12:40 UTC, the profile GET returned HTTP 200 with `autoload_enabled=false`, the same sole saved test URL,
and matching schedule days and hours. The earlier capture omitted the rate value, so rate equality is unverified.
The test URL entry remained configured and full restoration to the original manual mode remains unverified.

The KOSS test listing's owner-side price was 1800 RUB on two independent baseline reads. With scheduling off
and both exact rows active, the worker journaled the two price requests and expected 0 RUB before sending.
At 12:40:46 UTC, `POST /core/v1/items/{item_id}/update_price` set the KOSS row to 1801 RUB, and a separate
`GET /core/v1/items?status=active` read returned 1801. The rollback on the same endpoint set it back to 1800 RUB,
confirmed by a separate read at 12:40:47 UTC. Both writes returned HTTP 200 with `result.success=true`.
Both test listings were still active after the rollback. This measures the direct price round trip for one
headphones listing. A later import with an older price remains a separate experiment.

Strong-consistency `POST /stock-management/1/info` for the two active test listings returned HTTP 200 with an
empty object during both the post-publication and price passes. No quantity or reservation baseline was visible,
and no stock write was sent.

### Cleanup readback (15.12.2026)

The owner took down both test listings. At **12:45 UTC**, the two exact own-item detail reads returned HTTP 200
with status `old`. The filtered current report rows also showed `old`, while both ID mappings still agreed in
both directions. The active owner list returned to its pre-trial count of zero. The same overall report remained
`processing`, the last-successful summary returned 404, and the sampled history showed no newer run.

The original HTTPS fixture was restored and independently verified as HTTP 200 with an `Ads` root, zero ads and a
digest matching the original bytes. The last profile read confirmed scheduling off, the same saved test URL and
the same days and hours. The saved URL and schedule entry remained in the profile. Full restoration to the
initial manual-only state and equality of the schedule rate remain unverified.

The final wallet read returned both cash and bonus fields. Numeric balances were excluded from the retained
evidence, so equality against the earlier raw balances could not be checked across passes. Wallet operations
history had zero entries through **12:45:02 UTC**, from 12:08:59 UTC. The return of the two included slots and any
tariff-advance adjustments remain unverified.

[#2090](https://github.com/kalbac/woodev-plugin-framework/issues/2090) remains open for the outstanding M0b
measurements, including a usable stock baseline and round trip. The independent partner measurement
[#2089](https://github.com/kalbac/woodev-plugin-framework/issues/2089) still lacks access. M0b and M0p remain
incomplete.

### Remaining prerequisites for live tests

Confirm the owner profile's intended manual-mode state and verify a supported readback and rollback before any
live trial. For a URL trial, use an approved fixture route and retain the original bytes. Select eligible, saleable
goods with accurate listing data and authorized photos. Confirm the tariff's publication cost, how each test listing
will be closed, and which category requirements apply. Record every intended write before sending it. The immediate
upload needs separate authorization for that run.

### Read-only stock and feed preflight (15.12.2026)

Two short passes at **19:37–19:39 UTC** used the existing owner credentials. Account, profile, active-listing
and exact test-ID mapping reads returned 200. The owner had zero active listings. Both trial IDs still mapped
to distinct listings in `old` status. Each ID was passed individually to `POST /stock-management/1/info` with
`strong_consistency` set to both `true` and `false`. All eight calls returned HTTP 200 and exactly `{}`. This
extends the earlier observations to individual requests and both cache modes after closure. The
[sanitized fixture](m0b-read-shapes.json) records the response shapes.

**Write journal: empty. Measurement spend: 0 RUB.** The passes issued bearer tokens and used the documented
read-only stock POST. They sent no business writes and created no cleanup work.

#### Stock prerequisites and the positive control (M1/M10)

- The [Avito stock help](https://support.avito.ru/articles/2678) reviewed in November describes automatic stock
  management with a tariff, the «Расширенная» or «Максимальная» subscription, company status, and connected
  Autoload. The [Avito quantity help](https://support.avito.ru/sections/139?articleId=2664) describes listing-level
  quantity under «Несколько штук в наличии». The listed exclusions include animals, water transport and
  ready-made businesses. Only new mobile phones qualify within their category. These requirements come from
  the November [official-page review](api-map.md#5-stocks-остатки). On this pass the old quantity-help URL
  redirected to a generic help shell, the stock-help page exposed its title, and the Developers schema
  endpoint returned an IP restriction. The [mirrored Avito OpenAPI](https://github.com/MissiaL/avito-api/blob/main/references/avito-api-openapi.json)
  supplies the request and response contract.
- Headphones are outside those listed exclusions. The authenticated public XML metadata for `nausniki`
  returned 68 distinct tags including `Condition`, `AdType`, `ListingFee` and `Delivery`, with no listing
  quantity or multiple-quantity tag. The trial XML did not set a finite stock baseline. The stock help
  documents a separate stock file. The stock API write schema accepts an integer quantity by listing ID
  and exposes no switch to set or restore `is_multiple` or `is_unlimited`.
- Owner-side Autoload access still works with the scheduler off. A one-row order access probe with a current
  creation cutoff still returned 403, consistent with the earlier explicit business-delivery refusal. Company
  stock entitlement and the listing-level switch remain unverified. The order refusal cannot diagnose either
  stock prerequisite. A stock 200 with no matching row leaves stock access and quantity unknown.

The smallest positive control is **one already active, explicitly designated listing** on a stock-enabled
business profile, in an eligible category, with the switch on and a known finite quantity (for example, two
actual units and no open reservations). Call `info` with the exact Avito listing ID and `strong_consistency: true`.
Require a matched row with `is_multiple=true`, `is_unlimited=false` and an integer `quantity` equal to the
unreserved baseline. Repeat the read independently before planning a write. This control can use an
owner-designated listing when one becomes available, or a consented M0p partner listing whose stock read is
explicitly in scope. It requires no new placement and no test order. A positive read for a manually published
listing also answers that part of M10 if its publication origin is confirmed.

A write trial needs a separately authorized disposable listing with finite unreserved stock, a documented
way to close it without owner intervention, and confirmed zero incremental cost. Journal a one-unit change and
its rollback before either write, check the per-row result and a fresh strong read after each, and confirm the
original quantity and flags. No active positive control or documented self-contained goods create/close route
is available under this dispatch. The delivery sandbox is for logistics, and the public XML checker creates
no listings. The prior trial used two included slots and required owner-side closure. Whether a quantity PUT
enables the switch, how writes interact with reservations, and restoration after an order remain unmeasured.

#### Feed design evidence independent of stock (M3)

| Question | Evidence and next check |
|---|---|
| Schedule `rate` | Both profile reads showed one saved schedule entry with **`rate: -1`**. OpenAPI describes the count per period and gives an integer schema without a minimum or sentinel definition. Preserve the observed value in a read/merge design and leave its publication-limit meaning unresolved. Earlier reads did not record the rate, so rollback equality is still unknown. |
| `agreement` and round-trip safety | OpenAPI requires `agreement` when creating a missing profile. The existing profile GET omitted it. The GET also returned a null report email and exposed a boolean `allow_pay_over_limit`, while the documented update requires a string email and omits the over-limit field. An existing-profile POST and a second-link round trip remain unverified. Seek Avito confirmation of field-preserving updates or a disposable profile with a documented rollback. M0p read-only can establish how a real multi-feed profile reads. |
| URL shape and transport | The saved HTTPS fixture and the same path with an inert query parameter each returned identical empty XML bytes to our HTTP client. The official [public XML checker](https://autoload.avito.ru/format/xmlcheck/) exposes «По ссылке» independently of the seller profile. The checker can test URL reachability with approved staging endpoints serving the same known-good XML over plain `.xml`, PHP with a query string, and a REST path. Capture origin timestamp, method, user agent, `Accept-Encoding`, response encoding and bytes with a distinct path per run. This needs an approved instrumented HTTPS route. The existing fixture is static and empty. |
| Production downloader | Checker traffic would establish checker behavior. The scheduled downloader's URL acceptance, headers, compression and fetch-to-report timing still need a separately authorized production-path fetch against the instrumented route, with publishing and cleanup covered. The prior production trial establishes ingestion from one static HTTPS URL. |

The same `Url` report that began at **12:19:02 UTC** returned `success` from the current-report endpoint in
the pass that began at **19:37 UTC**, after still reporting `processing` at cleanup. It exposed no recognized completion timestamp in
the inspected fields, and `last_successful` still returned 404 on the follow-up. Neither response supplies the
downloader fetch time or an exact processing duration.

### §3.3 outcomes

| Row | Outcome on this run |
|---|---|
| M1 | **Proven** account, listing and private autoload reads, plus HTTP 200 empty stock responses for the sampled expired and active listings. **Still open** positive order access and a stock response with a usable quantity on an eligible listing, with and without access. |
| M3 | **Proven** scheduled ingestion from one static HTTPS fixture, scheduler stop with the saved URL and schedule days and hours preserved, and a later profile read of `rate: -1`. The [standalone checker](public-checker-dynamic-url-evidence.md) retrieved dynamic PHP over extensionless, `.xml` and query-string URLs. **Documented** creation-only condition for `agreement`. **Still open** the sentinel's meaning, rate rollback equality, live profile rewrite and second link, manual-mode restoration, URL removal, live manual import and production downloader URL and transport behavior. |
| M4 | **Proven** the earlier v4 error/404 combination, two-way listing mappings during processing, and [settled rows in both v4 views](#m4-historical-report-readback-20122026). Five distinct reports in one history page had distinct, descending start times. **Still open** ordering with tied or missing timestamps, exact XML-generation correlation, the earlier error cause, exact settle and fetch-to-report timing, mapping batch limit and a large-catalogue report. |
| M5 | **Observed** two included category slots consumed and no wallet entries in the measured window. **Still open** immediate versus scheduled upload, later charges and `ListingFee: Package` without a purchased package. |
| M6 | **Observed** that individual cabinet closure left both exact test listings in `old` with their mappings intact. **Still open** omission-to-archive timing, same-ID reactivation and cost, and past `DateEnd` closure before and after manual reactivation. |
| M7 | **Still open** 404, 500 and timeout handling on the only feed and beside a healthy feed. |
| M8 | **Still open** the same file ID in two feeds of one profile. |
| M9 | **Still open** adoption by `AvitoId`, overwritten fields, and the fate of pre-existing paid options. |
| M10 | **Still open** an eligible listing's stock round trip, reservation behavior, the multiple-quantity switch, manually published listings and restoration after an order. Order-dependent cases require the separate order gate. |
| M11 | **Proven** a direct price round trip with scheduling off. **Observed** the newer API price after two settled URL reports in the [single-listing December 20 trial](#m11-scheduled-price-control-20122026). Exact fetch-to-report attribution and broader category behavior remain open. |
| M12 | **Still open** category photo limits and whether Avito refetches an unchanged photo URL. |
| M16 | **Proven** that the observed token responses did not advertise a numerical limit. **Still open** the token quota and autoload-write limits. No live API 429 was observed or sought. |

### AP4 and AP7 handoff after Framework 2.1.64 (20.12.2026)

The [sanitized fixture](m0b-read-shapes.json) preserves three separate observations. The scheduled run
started at **12:19:02 UTC** and its current report still showed `processing` at the **12:45 UTC** cleanup.
The **19:37–19:39 UTC** passes saw `success` on current with the same source and start time, and 404 on
last-successful. The fixture records no exact report-ID equality across those passes. The current item
rows and bidirectional mappings were sampled during processing and cleanup. No current item rows were
captured alongside the late success. Separately, the KOSS listing's 1800 → 1801 → 1800 RUB price round trip finished
with scheduling off at **12:40:47 UTC**. The served v2 fixture already priced that row at 1800 RUB.
The report began before the API price change. Its later success supplies no evidence of a newer fetch,
and no price was read after success. No requests to the owner profile were made in this offline follow-up.

| Gate | Ready for offline acceptance | Evidence still needed for live acceptance |
|---|---|---|
| AP4 · M3 | Read-only access states, static HTTPS scheduled ingestion, dynamic PHP validator controls, observed `rate: -1` | Production fetch of the exact shipped route and confirmed profile round trip preserving other feeds, schedule, rate, email and billing flag. A supported rollback for null email and the undocumented billing field, effective link limit, and manual-mode restoration remain open. |
| AP4 · M5 | Scheduled test used two included slots and showed no wallet operations during the sampled window | Immediate upload on run-specific owner approval, comparison with the scheduled path, and verified cost including the effect of `Package` without a package. A checker receipt is format-only. Do not attempt a case that may fall back to paid placement. |
| AP7 · M4/M11 | Direct price write/read/rollback, plus [settled rows in both v4 views and sample report ordering](#m4-historical-report-readback-20122026) | See the [December 20 trial](#m11-scheduled-price-control-20122026) for post-settlement price reads. Exact XML-to-report attribution and tied or missing timestamps remain open. M4 also retains the mapping batch limit and real large-report shape. M11 retains broader price-write category coverage. |
| AP7 · M1/M10 | Empty stock reads support an unknown quantity state | One designated active listing with known finite unreserved stock and the several-units switch enabled on a stock-enabled business profile. A positive read is the first step. Stock round trip and reservation behavior have separate gates. |

#### M4 historical report readback (20.12.2026)

In the single authorized owner-profile pass at **23:04:43–44 UTC on 19.12.2026** (20.12 Moscow time),
all nine requests returned HTTP 200. This includes authentication, owner account identification, and
seven v4 reads. One bounded history page contained five distinct `Url` reports in strictly descending
order by `started_at`. The latest started at **12:19:02 UTC on 15.12.2026** and showed `success`. The
other four showed `error`. All five start times were distinct and present. The sample leaves tied
or missing timestamps, ordering across pages, and numeric report-ID ordering unverified.

Each view was read as summary → filtered items → summary. Both `current` summaries and both
`last_successful` summaries showed `success` with the exact report ID and start time from the history
entry. Each item response contained both historical test rows in `old` status. The two distinct listing
mappings agreed across views, and both rows carried warning `2303` and informational codes `1504` and
`3013` regardless of message order. Neither item response echoed the report ID. The matching summary
brackets support the row association within this pass.

The pass establishes settled rows for the historical report. Its correlation to the exact served XML
generation and a fresh price read after a distinct later import of older XML pricing remain open. No
price read, upload or account mutation was part of the pass.

#### M11 scheduled price control (20.12.2026)

This owner-approved trial followed the evidence checklist from
[#2366](https://github.com/kalbac/woodev-plugin-framework/pull/2366) and
[#2367](https://github.com/kalbac/woodev-plugin-framework/pull/2367). The owner activated one
previously mapped test listing. The same saved HTTPS link served one offer at A (1800 RUB). With
scheduling still off, the direct price write set B (1801 RUB) at **17:18:53 UTC** and an independent
owner listing read confirmed B. The owner then enabled the saved schedule for the intended single window.

| UTC report start | Full A response completed | Scoped read after settlement |
|---|---|---|
| 17:53:03 | 17:53:07 | At 18:00:12, the first report row was active and the listing price was B. A distinct second run was already processing. |
| 18:00:09 | 18:00:10 | At 18:05:01, both reports showed success, the second report row was active, and the sole active listing still showed B. |

The hosting evidence shows two distinct complete successful GET responses of the exact staged A bytes.
Each completion was close to, and **after**, the start of the corresponding `Url` report. This is a timing
correlation. The requesting client and the exact bytes ingested by either report remain unverified. An
earlier external GET at 17:52:12 UTC was separate and is weaker correlation evidence.

The second run was outside the intended one-window plan. The API still showed scheduling on at
18:00:12 UTC and off at 18:05 UTC after the owner stopped it. Each exact active row was matched to the
same listing mapping and bracketed by matching before/after `current` summaries when its report was
exposed. History identified the two reports independently, and both reached `success`. At 18:05 UTC,
`last_successful` still referred to the December 15 run while `current` referred to the second December 20
run. The older pointer gives no settlement or row evidence for either new report.

This sample observed B after the first settled report while the second was processing, and again
after both settled. It establishes the price read at those checkpoints for this listing and profile.
Whether a later import can overwrite a newer API price in another run or category remains open.

**Rollback.** At 18:07:07 UTC, the API confirmed scheduling off and the saved feed, schedule
(including rate), report email and billing flag matched the pre-trial baseline. Both reports were
settled and there was no third report in bounded history. A single approved direct write restored
1800 RUB and an independent listing read at 18:07:08 UTC verified it. The owner then archived the
test listing. The final API pass at 18:39:42 UTC found both historical rows in `old` with mappings
intact, zero active listings, scheduling off, the same saved profile fields and no later import in
bounded history. Own-item detail omitted prices. A filtered inventory read at 18:40:45 UTC independently
matched the archived test listing at 1800 RUB. Hosting independently verified restoration of the
checksum-identical empty fixture and prior route configuration, with no further GET after 18:00:10
through 18:06:50 UTC. The saved URL and schedule remained configured and disabled.

**Cost and acceptance.** The owner approved the run under the account's 100 RUB daily view cap.
The live trial did not measure spend. See the [billing-screen follow-up](#billing-screen-follow-up-21122026)
for the later snapshot. The trial leaves AP4 open
for the shipped route and downloader behavior. For AP7, use distinct report identity, a matching
settled row, version exposure and the required chronology together before allowing automatic
reconciliation. Require a report start after the tracked version's first complete response under
the [Framework contract](../../wiki/marketplace-admin.md#first-complete-xml-get-per-offer-version-2346).
When attribution, order or identity is unresolved, keep the reconciliation gate closed and retain the
independent listing price as sampled evidence. M0b remains incomplete. The independent M0p partner
measurement still lacks access.

#### Billing-screen follow-up (21.12.2026)

At about **01:35 Moscow time on December 21** (**22:35 UTC on December 20**), the owner supplied two
Avito Pro screenshots. **Operations → All** showed December 15 as the latest visible date, with prior
included placements. **Target actions → Views**, sorted newest first, showed a single visible
December row dated December 15, with two views totaling **3 RUB**. The December dashboard showed
zero additional views expected at capture.

Neither screen showed a new operation or view charge for the December 20 trial by that capture.
The 3 RUB was displayed on the December 15 row. Final invoiced cost, separate charges and any later
adjustments remain unverified.

#### First live checks once explicitly authorized

1. **M4 historical control, read-only, [completed for this sample](#m4-historical-report-readback-20122026).**
   On the named owner profile, allowlist account self and the v4
   history, current summary/items and last-successful summary/items reads. Retrieve a bounded history page,
   then current summary → current items filtered to the two exact test IDs → current summary. Keep raw IDs
   in memory only. Accept item association only if both summary reads have the same report ID and start
   time, and the item response matches that report wherever it carries a report ID. If the historical run is
   still current, compare source, start time and expected row mappings with the saved control.
   Record only status and identity comparisons, row count, enum values, codes and chronology. A missing
   or replaced historical report ends this check. Compare history and last-successful independently, and
   accept an ordering signal only if it can distinguish separate uploads, including a tie or missing value
   in any proposed timestamp sort. Respect the measured v4 budget of 10/min including refusals. This can
   recover settled rows if still exposed. The two closed rows cannot provide the M11 or stock control.
2. **M4/M11 new control.** The prerequisites are a designated disposable active listing with verified
   zero incremental cost, an instrumented HTTPS feed and complete profile and listing rollback. Obtain
   express approval for this run's price writes and one later import, plus the separate instruction if
   using `POST /autoload/v1/upload`. Keep unrelated links and schedules intact and journal each authorized
   write before sending it. Record listing price A, serve a distinct approved XML generation with A, set
   B via API and verify B via an independent owner listing read. Then observe a distinct later fetch of
   the A generation. Capture full successful GET evidence for the exact generation, report ID and order,
   and confirm the exact item row in that report at success using the summary/items/summary check.
   Require report start after the tracked version's first complete response as specified by §10 and
   [Framework's exposure and reconciliation contract](../../wiki/marketplace-admin.md#first-complete-xml-get-per-offer-version-2346).
   A server-side complete GET alone cannot identify Avito or prove ingestion. If chronology or version
   correlation is ambiguous, keep the reconciliation gate closed. Immediately read the owner listing
   again and record whether A returned, B survived, or another result needs investigation. Restore and
   read back the approved baseline; close only the designated test listing if the trial created it.
3. **M1/M10 stock control, read-only.** Confirm the designated listing is active, finite, has the
   several-units switch on and has a known unreserved baseline. Use the exact listing ID with
   `POST /stock-management/1/info` and `strong_consistency: true`, then repeat independently as above.
   A partner profile requires its own written consent and method allowlist. Keep stock writes gated
   until the matched numeric baseline and independent rollback are verified. No order is needed for
   this first check.

## Related

- [API map](api-map.md) — the sources for the limits and the paid-access claims
- [Spec input](spec-input.md) — open question Q-2 that this measurement answers in part
- [Access needed](access-needed.ru.md) — the owner-side setup that a clean measurement would still need
- [Avito plugin design §3](../../specs/2026-11-30-avito-plugin-design.md#3-phase-0--measure-before-the-design-is-final)
- [Research index](README.md)
