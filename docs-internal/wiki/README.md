# Wiki — Compiled Topic References

Deep-dive articles on specific framework topics, patterns, and conventions.
Unlike gotchas (which are "don't do X, do Y"), wiki articles explain concepts
and provide reference material.

## Articles

- [v2 extension-point pattern: WooCommerce hook registration](v2-extension-point-pattern.md) — WC hooks are registered by `Woocommerce_Plugin` from its own constructor; the platform-neutral base declares no WC-named method (the old `add_woocommerce_hooks()` stub was removed in P4 Task 5)
- [Capability-Gated Feature Seam](capability-gated-feature-seam.md) — the reference pattern for optional behaviour: feature logic at a guaranteed invocation point, gated by `supports( FEATURE_* )`, delegating to a named seam, inert by default. `payment-gateway` is the exemplar; the s3 shipping box-packing seam is the newest instance (ADR-006)
- [Rig pickup walkthrough](rig-pickup-walkthrough.md) — the order that actually works on the rig (cart → `/classic-checkout/` → the right shipping method), moved out of `CURRENT-STATE.md` in s87 because it is a procedure, not state
- [Pickup trigger: where it is drawn, and what it says](pickup-trigger-placement-and-text.md) — the ownership split behind the checkout pickup button: the FRAMEWORK decides placement (`woodev_pickup_slot_placements`, default `['rate']` since #323, with a mandatory `'review'` fallback), the carrier plugin decides the TEXT (`woodev_pickup_map_i18n`, keys `trigger`/`triggerChange`)
- [Ticket → fix → reply](ticket-to-fix-loop.md) — the development half of the support loop (#780): one linked issue in the plugin repo, verify against released code, PR sections, customer-reply draft as an issue comment; Support AI places it, Maksim sends
- [Framework architecture — subsystems, base classes, seams](architecture.md) — the map of what lives where: subsystems, base classes and the seams a plugin extends. Extracted from `CLAUDE.md` in s86 when that file became a pure gateway; opened on demand, not at session start
- [Marketplace layer and PHP-driven React admin](marketplace-admin.md) — the `Woodev\Framework\Marketplace` module (shipped since 2.0.29) on the Shipping/Payment pattern: `Marketplace_Plugin` base, adapter contract, classification of the Ozon plugin, settings placement, records REST/table contracts, Ozon migration and implementation cards (#1675)
- [The local rig — how it got this way](local-rig.md) — why the rig's fixtures, options and the two location providers are set the way they are, and which container is which. Moved out of `CURRENT-STATE.md` in s91, which now keeps only the current values
- [Orchestrating agents with Orca](orchestrating-agents-with-orca.md) — how multi-agent work is actually run here: worker plus cross-lineage critic, worktree placement, the launch traps, and what of Orca we deliberately did not adopt
- [Sizing a wave of Claude workers](sizing-agent-waves.md) — where the live 5-hour and weekly figures are read, how to count agents on both computers, the formula and the measured cost per worker (operator, 25.11.2026)
- [Direct mode and bot mode](bot-mode.md) — the two ways of working: what differs, who owns what, how a save is forwarded and the bridge step (operator, 25.11.2026)
- [Two machines — the Windows desktop and the macOS laptop](two-machine-setup.md) — what travels by git, what by the gitignored transfer bundle, what is reinstalled, and where the two platforms differ for an agent (s135)
- [Checkout compatibility matrix](checkout-compatibility-matrix.md) — Checkout Field Editor, FOX Currency Switcher and WooCommerce Subscriptions beside the framework: what works, what breaks, how each row was verified (#1647)
- [eCheck/ACH Audit — Removal Plan](echeck-ach-audit.md) — (historical audit — deprecation-cycle mitigations superseded by ADR-005; several phases since executed)

## Article Format

See [../DOCS-SCHEMA.md](../DOCS-SCHEMA.md) → "Wiki Article Format": an H1 and a `## Related` section
are the whole mandate. The Overview/Details template that stood here disagreed with the schema.

## Related

- [../GOTCHAS.md](../GOTCHAS.md) — gotcha index
- [../adr/README.md](../adr/README.md) — architecture decisions
