# Avito Autoload category dependencies

The AF7 directory read on 16 December 2026 used the existing M0b owner credentials. One
`client_credentials` exchange followed by the documented tree GET and three field GETs
returned HTTP 200. Anonymous requests to both documented GET operations returned HTTP 401.
The public template tree and developer portal returned an IP restriction on this run.
The analogous anonymous website fields URL returned HTTP 404. An
[earlier public tree read](api-map.md#33-categories-and-fields--machine-readable) had succeeded.
The partner profile was outside the probe.

The [developer operation](https://developers.avito.ru/api-catalog/autoload/documentation#operation/userDocsNodeFields)
documents the response. The repository's earlier official OpenAPI extraction and the
[mirrored OpenAPI](https://github.com/MissiaL/avito-api/blob/main/references/avito-api-openapi.json)
describe `fields[].content[].dependencies[]`. The outer `clause` combines the pairs with
`and` or `or`. A pair tests an allowed value, presence, or absence. An action can make
a field visible, hidden or required. A `required` action changes requiredness alone.
Content entries can represent alternative definitions of one tag. The participating
XML fields in these excerpts each had one content entry.

The [sanitized fixture](m2-directory-fields.json) records selected fields from the actual
directory responses. It keeps the dependency groups and relevant inline value labels.
It omits unrelated fields, dictionaries, and the rest of each response.

Decoded response byte counts and per-request timings were not retained, so the largest field
response by decoded size cannot be identified. During the next already authorized read, record
both metrics for the tree GET and every sampled field GET.

| D4 category | Leaf | Measured dependency |
|---|---|---|
| Sporting headphones | `naushniki_strelkovye` | `WholesaleMinOrderType` becomes required when `WholesaleType` is «Да». `DeliverySubsidy` is visible for «ПВЗ» or «Постамат». |
| Dog and cat footwear | `obuv_2304199` | `ReturnPolicy` is hidden for empty `Delivery` and visible for «ПВЗ». `WholesalePacking` becomes required when `WholesalePackingCount` is filled. |
| Refrigerators | `xolodilniki` | `Shelf` is required while visible. Visibility requires «Б/у» and either «Отдельностоящий» or «Встраиваемый». `MultiItem` uses «Новое» and «Отдельностоящий». |

These payloads contained a two-pair AND and OR clauses with one pair, including a
pair with several allowed values. The test for an OR with multiple pairs uses
the published grammar as a constructed case. `Delivery` is a checkbox field with
an inline list captured per leaf. The refrigerator metadata names `MultiName` as
the shared variation group tag and shows it when `MultiItem` is «Да». The same
payload describes an implicit «Да» in the `MultiItem` prose and supplies no
structured default. The probe did not exercise how Avito applies this default
on import or select among overlapping content variants.

The framework contract takes normalized rules and resolved values. An adapter
decides which provider content variant applies and how to supply a provider
default. The three leaves establish directory coverage for these sample goods.
Full D4 section selection and plugin publication remain AP2 work.

## Related

- [M2 and AF7 in the Avito design](../../specs/2026-11-30-avito-plugin-design.md#71-categories-d4)
- [Prior owner-profile measurements](measurement.md)
