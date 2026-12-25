# `is_need_license()` (presentation) vs `is_license_required()` (enforcement)

> [licensing/two-layer] Two near-identical method names live on different classes and mean
> opposite-trust things. Confusing them reintroduces the exact piracy hole the design closes.

## The trap

Since S3.1 (2026-06-10) licensing has a deliberate **two-layer** model with two confusingly-similar predicates:

| Method | Class | Layer | Trust | Governs |
|--------|-------|-------|-------|---------|
| `is_need_license(): bool` | `Woodev_Plugin` (base) | L1 — local intent | **UNTRUSTED** (a plugin/fork sets it freely) | **presentation only**: license-page block, admin nags, the WC settings form-wrap, the license action-link, the activate/deactivate form-submit handlers |
| `is_license_required(): bool` | `Woodev_Plugins_License` | L2 — server authority | **TRUSTED** (only a verified server-signed claim can flip it; default `true`) | **enforcement**: the outcome of `is_license_valid()` / `is_active()` for a license-free product |

## ❌ Wrong — gates a feature/enforcement on the local flag

```php
// In a plugin, or a future framework feature gate:
if ( $this->is_need_license() ) {
    $this->run_premium_feature(); // ❌ a pirate sets is_need_license()=false → unlocks for free
}

// Or, worse, leaking the local flag into the enforcement helpers:
public function is_license_valid() {
    if ( ! $this->plugin->is_need_license() ) { // ❌ NEVER — local flag must not validate
        return true;
    }
    ...
}
```

## ✅ Correct

- **Unlock features / treat as licensed** → consult **enforcement** only:
  ```php
  if ( $this->get_license_instance()->is_license_valid() ) { // routes through is_license_required() (server)
      $this->run_premium_feature();
  }
  ```
- **Render the license UI / suppress nags** → consult the **local** flag:
  ```php
  if ( ! $this->is_need_license() ) {
      echo 'Лицензия не требуется';
      return;
  }
  ```

## Why it matters

`is_license_required()` is the anti-pirate chokepoint: it reads no local option and is never influenced by `is_need_license()`. If signing (S3.1 spec §4) later makes `is_license_required()` read a **verified** server claim, the trap gets sharper — a developer "simplifying" by gating enforcement on the local `is_need_license()` would hand pirates free feature unlock. The unit test `LicenseNeedLicenseFlagTest::test_anti_pirate_flag_does_not_validate_license` locks this invariant; do not weaken it.

## A third question: «is this licence in force?» (#1270)

The licence GATES (checkout rate, new carrier actions, the notices) ask neither of the two above and neither of the
plain accessors `is_license_valid()` / `is_active()` — those read a plain status option, which is one `update_option()`
from forged. They ask `Woodev_Plugins_License::is_license_in_force()`, which rests on the server-signed claim alone:
a verified stored claim for THIS site and plugin that says `license_required === false`, or `license_status === 'valid'`
and `now <= license_expires` (`null` = lifetime). No claim → not in force. A plugin with no store product is never gated.
There is no constant, filter or option that switches it off — do not add one, and do not "fix" a failing test by
reading `is_need_license()` or the status option instead.

On confirmed merchant deactivation, the licence engine must discard the persisted signed claim
and its memoized copy as well as clearing the separate display status. The EDD response must carry
both `success: true` and `license: "deactivated"` before either state is cleared (#2392).
The per-plugin deactivation marker skips automatic refreshes and the weekly check until activation
succeeds, so a retained key stays editable on the licence page.

Two rules that follow from it. A carrier's OWN order action (declared through `woodev_shipping_order_actions`) is gated by
default — `Order_Actions::perform()` refuses it before `woodev_shipping_perform_order_action` runs — unless its declaration
carries `'read_only' => true`. And a stored key with no usable claim (absent, or past its own 14 days) is refreshed promptly:
`Woodev_Plugins_License::schedule_claim_refresh()` (queues a cron event; asked by a refused
checkout, by activation / upgrade) and `refresh_claim_on_admin_init()` for a store manager (a synchronous refresh that unschedules the pending event once a claim lands). Both automatic paths draw from ONE per-plugin budget with exponential backoff — 15 min, 1 h, 6 h, then 24 h forever — kept in the autoload-off option `woodev_{id}_claim_refresh_state` (`failures`, `next_at`; a regular option so a broken object cache cannot reset it), written BEFORE the HTTP call and cleared when a verified claim is stored. A pending cron event never holds the budget (only the attempt spends it), so a cron that cannot run on a WP-Cron-off site cannot starve the manager. Human actions (activate, save, «Проверить», the weekly check) are never throttled. Why so strict: old plugin versions stay installed for years, and a licence server that cannot answer must not be hit more than once a day per site and plugin. A verified claim that SAYS
`expired` is the server's answer and is NOT re-fetched on that path — only the weekly check renews it.

## Related
- Spec: [platform-v2-s3-licensing-need-license-spec](../archive/platform-v2-s3-licensing-need-license-spec.md) (§2 two-layer model, §3.3, §6 anti-pirate)
- [contract-string-not-derivable](contract-string-not-derivable.md) — another "looks derivable but isn't" licensing/shipping trap
- woodev-core server half (in the separate woodev_theme repo, not this checkout; Windows desktop path `D:\Projects\woodev_theme\docs\superpowers\specs\2026-06-10-woodev-core-license-authority-signing-spec.md`)
