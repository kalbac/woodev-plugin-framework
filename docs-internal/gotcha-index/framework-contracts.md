# Gotcha index — [framework/contracts] What the framework guarantees to its consumers

> One line per gotcha in this topic; the detail is in the linked file. Map of every topic:
> [../GOTCHAS.md](../GOTCHAS.md). Format and the write protocol: `DOCS-SCHEMA.md` → "GOTCHAS.md Format".

- [framework/contracts] **A new method or argument — optional too — on an interface a plugin implements fatals every released implementer, because the fleet loads the highest framework copy. Add a separate optional interface.** → [a-method-added-to-an-adapter-interface-fatals-released-plugins](../gotchas/a-method-added-to-an-adapter-interface-fatals-released-plugins.md) (#1999)
- [framework/contracts] **A run's account claim token read from the account row at the first remote call may be another run's. Take the hold the job hands over (`Receives_Export_Claim`) and let `Claim_Lost` through.** → [a-claim-read-from-the-account-row-may-be-another-runs](../gotchas/a-claim-read-from-the-account-row-may-be-another-runs.md) (#2054)
- [framework/contracts] **Sweeping for a boundary by one spelling of its call finds only that spelling — four sweeps in a row each declared #594 finished; redact at the SINK, not at the call sites.** → [grep-the-sink-not-one-spelling-of-it](../gotchas/grep-the-sink-not-one-spelling-of-it.md) (s101)
- [framework/contracts] **A field that is a VIEW of another must be derived at the boundary, never at the display sites.** → [derive-a-view-field-at-the-boundary-not-at-display-sites](../gotchas/derive-a-view-field-at-the-boundary-not-at-display-sites.md) (s64)
- [framework/contracts] **A cross-provider `within` is handed over as COMPONENTS, never as a key — no key translation layer is needed or wanted.** → [a-cross-provider-within-is-handed-over-as-components](../gotchas/a-cross-provider-within-is-handed-over-as-components.md) (s76)
- [framework/contracts] **Only the authenticated seller claim is unique. A nullable confirmation flag keeps the composite key compatible with ambiguous legacy seller IDs.** → [only-confirmed-marketplace-seller-ids-are-unique](../gotchas/only-confirmed-marketplace-seller-ids-are-unique.md) (#2321)
- [framework/contracts] **A late inactive observation can belong to an earlier XML closure. Carry the exact published offer version with the marketplace evidence.** → [feed-closure-confirmation-needs-the-published-version](../gotchas/feed-closure-confirmation-needs-the-published-version.md) (#2388)
- [framework/contracts] **A reasonless cancellation can succeed before the order stops looking open. Distinguish a confirmed refusal from an unknown outcome in the adapter.** → [reasonless-cancel-needs-confirmed-refusal-evidence](../gotchas/reasonless-cancel-needs-confirmed-refusal-evidence.md) (#2397)

## Related

- [../GOTCHAS.md](../GOTCHAS.md) — the topic map
