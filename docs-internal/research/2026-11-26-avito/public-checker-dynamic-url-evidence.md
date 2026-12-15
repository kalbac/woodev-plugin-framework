# Avito M3 public checker: dynamic URL evidence

## Scope

This research note records a public standalone XML checker experiment using the validated synthetic fixture from [#2317](https://github.com/kalbac/woodev-plugin-framework/pull/2317) (`avito-m0b-manual-v2.xml`, blob `318522493afc587861c8cad1ba95c8eace7aa98e`, 1,876 bytes). It is evidence for the public validator only.

## Observations

Direct control GET requests to an isolated dynamic PHP route returned HTTP 200, XML, and the same 1,876-byte body for each tested variant. Three public checker URL-mode runs (extensionless, `.xml`, and query-string variants) each returned HTTP 200 on submission and result, with result status `success`. An isolated sanitized server log showed one matching successful retrieval per variant, each 1,876 bytes. Attribution is based on timing and variant; no IP or user-agent evidence was available.

## Limits and follow-up

This verifies dynamic PHP serving and these URL variants for the public validator. It does not verify scheduled downloader behavior against dynamic PHP or REST, compression, user-agent handling, or profile writes. Scheduled downloading was separately verified against static HTTPS in [#2318](https://github.com/kalbac/woodev-plugin-framework/pull/2318). No live cabinet changes or publication were performed. Cleanup is confirmed: the temporary route and its files were removed. Requests to the former routes now redirect to unrelated WordPress RSS or home page content; independently checked redirected bodies differ from the fixture. The demo home still responds successfully, and the original empty test feed still responds successfully with its pre-test SHA-256 and origin modification time unchanged during M3. These checks confirm cleanup and fixture isolation; they do not extend the experiment’s validator-only scope. Production scheduled dynamic downloading remains open.

## Related

- [#2090](https://github.com/kalbac/woodev-plugin-framework/issues/2090) — research item
- [#2317](https://github.com/kalbac/woodev-plugin-framework/pull/2317) — validated synthetic fixture
- [#2318](https://github.com/kalbac/woodev-plugin-framework/pull/2318) — static HTTPS scheduled downloader evidence
