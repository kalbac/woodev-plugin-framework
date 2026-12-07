# Gotcha index — [perf/*] Payload size and wire cost

> One line per gotcha in this topic; the detail is in the linked file. Map of every topic:
> [../GOTCHAS.md](../GOTCHAS.md). Format and the write protocol: `DOCS-SCHEMA.md` → "GOTCHAS.md Format".

- [perf/memory] **A wp-cli `memory_get_peak_usage()` carries a ~130 MB baseline the web request lacks — 262 MB in CLI was 130 MB on the storefront; attribute per stage in the WEB request before picking the repo to fix.** → [a-cli-memory-peak-is-not-the-web-request-peak](../gotchas/a-cli-memory-peak-is-not-the-web-request-peak.md) (s176)
- [perf/payload] **A raw JSON byte count is not a wire cost: a repetitive locale table grew +47 KB raw and +503 bytes after gzip (96:1). Measure compressed, and confirm `Content-Encoding` on the real response.** → [a-raw-payload-size-is-not-a-wire-cost-measure-it-after-gzip](../gotchas/a-raw-payload-size-is-not-a-wire-cost-measure-it-after-gzip.md) (s118)
- [perf/meta-query] **An OR of `EXISTS` meta clauses joins the meta table ONCE PER KEY with the key only in `WHERE` — `~d^N` rows. Orders page: 11.7 s / 10 k orders at 4 carriers.** → [an-or-of-exists-meta-clauses-joins-the-meta-table-once-per-key-unpredicated](../gotchas/an-or-of-exists-meta-clauses-joins-the-meta-table-once-per-key-unpredicated.md) (s140)
- [perf/id-query] **Pushing the period into the orders id query wins 20× for a 1-week window and LOSES 26–36 % on the unfiltered page and on windows past a few % of the store — narrow only behind a probe.** → [narrowing-the-id-query-by-a-date-window-only-pays-below-a-few-percent-of-the-store](../gotchas/narrowing-the-id-query-by-a-date-window-only-pays-below-a-few-percent-of-the-store.md) (s141)

- [perf/labels] **An exact label set can hide behind 300 newer single labels; require all keys in SQL and continue older batches past supersets.** → [an-exact-label-set-can-hide-behind-newer-single-labels](../gotchas/an-exact-label-set-can-hide-behind-newer-single-labels.md) (#2273)

## Related

- [../GOTCHAS.md](../GOTCHAS.md) — the topic map
