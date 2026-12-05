# Gotcha: [tooling/phpstan] PHPStan dies on the WooCommerce internals supplement — stale `vendor/`, or a WooCommerce stubs release without its supplement yet

**Discovered:** 05.12.2026, #1600.

## What happens

`phpstan analyse` stops before analysing: either the included file
`vendor/woocommerce/php-stubs/supplements/woocommerce-internal.php` does not exist, or it throws
`woocommerce/php-stubs has no WooCommerce supplement for php-stubs/woocommerce-stubs X.Y.Z`.

## Root cause

`php-stubs/woocommerce-stubs` leaves out `src/Internal` and `src/StoreApi`. `woocommerce/php-stubs` fills the gap
with one stub per WooCommerce stubs version, and its include file picks the one matching the INSTALLED version.
It never falls back to another version.

- A checkout or worktree whose `vendor/` predates #1600 lacks the package, or holds woocommerce-stubs 10.5,
  which has no supplement (they start at 10.9.4; `composer.json` requires `^11.0`).
- The repo tracks no `composer.lock`, so CI resolves the newest woocommerce-stubs. Its supplement is published
  a few hours later (2.5–5 h for 11.2.2, 11.3.0, 11.3.1). In that window CI is red with no change of ours.

## Fix

```bash
# ❌ a local, gitignored composer.lock from before the change keeps the old set
composer install

# ✅ resolves the new package and the matching supplement
composer update
```

CI red inside the release window: re-run the job once the supplement is out. Do not restore an `ignoreErrors`
pattern for the internal class — with the supplement loaded it matches nothing and fails the run itself.

The card said the package existed only as `dev-trunk`; it now has date tags (`v2026.12.04.1`), so
`composer.json` requires a tagged release and keeps `minimum-stability: stable`.

## Related

- [two-machine-setup](../wiki/two-machine-setup.md) — `vendor/` and `composer.lock` are per machine
- [phpstan-windows-parallel-worker-segfault](phpstan-windows-parallel-worker-segfault.md) — another PHPStan run that fails without a code error
