# Gotcha: [tooling/phpstan] The two WooCommerce stub packages are pinned as a pair — a stale `vendor/` or a mismatched bump kills PHPStan

**Discovered:** 05.12.2026, #1600.

## What happens

`phpstan analyse` stops before analysing: either the included file
`vendor/woocommerce/php-stubs/supplements/woocommerce-internal.php` does not exist, or it throws
`woocommerce/php-stubs has no WooCommerce supplement for php-stubs/woocommerce-stubs X.Y.Z`.

## Root cause

`php-stubs/woocommerce-stubs` leaves out `src/Internal`. `woocommerce/php-stubs` fills the gap with one stub per
WooCommerce stubs version, and its include file picks the one matching the INSTALLED version. It never falls back
to another version.

- A checkout or worktree whose `vendor/` predates #1600 lacks the package, or holds woocommerce-stubs 10.5,
  which has no supplement (they start at 10.9.4).
- A supplement is published a few hours after its woocommerce-stubs release (2.5–5.5 h for 11.2.2, 11.3.0,
  11.3.1). The repo tracks no `composer.lock`, so an open constraint would let CI resolve the new stubs inside
  that window and go red with no change of ours. Therefore `composer.json` pins BOTH packages to exact versions.

## Fix

A stale checkout:

```bash
# ❌ a local, gitignored composer.lock from before the change keeps the old set
composer install

# ✅ resolves the pinned pair
composer update
```

## How to bump the pair

Dependabot proposes it weekly as one grouped PR (`woocommerce-stubs` group in `.github/dependabot.yml`). By hand:

1. Pick the new `php-stubs/woocommerce-stubs` version X.Y.Z.
2. Pick the newest `woocommerce/php-stubs` tag and check it ships `supplements/woocommerce-internal/X.Y.Z.neon`.
3. Set both exact versions in `composer.json`, run `composer update`, then `composer phpstan`.

```jsonc
// ❌ an open range: a new upstream release changes CI by itself
"php-stubs/woocommerce-stubs": "^11.0",
"woocommerce/php-stubs": ">=2026.12.04",

// ✅ exact pair, changed only in a bump PR
"php-stubs/woocommerce-stubs": "11.3.1",
"woocommerce/php-stubs": "2026.12.04.1",
```

A bump PR opened inside the publication window is red on its own: once the supplement is out, comment
`@dependabot recreate` (or bump `woocommerce/php-stubs` by hand). `main` and other PRs stay green.

`woocommerce/php-stubs` alone may be bumped at any time; the reverse is not guaranteed. Do not restore an
`ignoreErrors` pattern for the internal class — with the supplement loaded it matches nothing and fails the run.

The card said the package existed only as `dev-trunk`; it has date tags, so `composer.json` pins a tagged release
and keeps `minimum-stability: stable`.

## Related

- [two-machine-setup](../wiki/two-machine-setup.md) — `vendor/` and `composer.lock` are per machine
- [phpstan-windows-parallel-worker-segfault](phpstan-windows-parallel-worker-segfault.md) — another PHPStan run that fails without a code error
