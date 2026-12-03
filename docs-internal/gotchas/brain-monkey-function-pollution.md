# Brain Monkey function definitions leak across tests — PHP can't un-define a function

> [testing/unit] — discovered 2026-06-08 fixing PR #20 Unit tests.

## The trap

`HelperTest` mocks a WC function:

```php
Functions\expect( 'wc_format_decimal' )->...   // Brain Monkey DEFINES wc_format_decimal
```

PHP **cannot un-define** a function once it exists. Brain Monkey's `tearDown()` clears the
expectation, but the function symbol stays defined for the rest of the process. So a later
test in the same run sees `function_exists('wc_format_decimal') === true`.

`PlatformNeutralHelperTest::test_format_percentage_falls_back_without_woocommerce_helper` tests
the **WP-only fallback** (it expects `dp=false → 0 decimals`, unlike real WC's `→ 2`). Its code
path is `if ( function_exists('wc_format_decimal') ) { … } else { fallback }`. Once polluted,
`function_exists` is true, the code calls `wc_format_decimal`, and Brain Monkey throws
`"wc_format_decimal" is not defined nor mocked in this test`.

It depends on **test order**: CI runs `HelperTest` before `PlatformNeutralHelperTest`
(alphabetical) → deterministic failure on CI; locally the order differed → passed. Classic
"passes locally, fails on CI."

## Fix

Run the fallback test in a clean process so the function is genuinely absent:

```php
/**
 * @runInSeparateProcess
 * @preserveGlobalState disabled
 */
public function test_format_percentage_falls_back_without_woocommerce_helper(): void { … }
```

(This is function-table isolation, distinct from the Windows class-table caveat — the autoloader
is inherited but `wc_format_decimal` is runtime-defined, not autoloaded, so a fresh process has
it absent.)

## Why it matters

A test that asserts behaviour **when a function is absent** is fragile: any other test that
`expect`/`when`s that function poisons it for the rest of the process. Don't "fix" it by
mocking the function (that tests the wrong branch and reimplements the fallback in the mock).

## How to apply

- To test an `if ( function_exists(...) ) {…} else {…}` *else* branch, isolate the test in a
  separate process; you cannot make a once-defined function un-exist.
- `passes locally / fails on CI` for a `function_exists` test → suspect cross-test function
  pollution + test ordering.

## The worst instance of this: never mock `WC()` (s46)

Mocking `WC()` itself — `Functions\when( 'WC' )->justReturn( $fake )`, to fake a cart or session
— is the same trap with the widest blast radius, because **every** WooCommerce-touching guard in
the framework is written `! function_exists( 'WC' ) || ! WC()->something`. Defining `WC` poisons
`function_exists( 'WC' )` process-wide, so every one of those guards flips to the "WooCommerce is
available" branch in every later test in the run.

Measured while fixing the SP-5 constraint readers: one such mock turned a green suite into **12
errors**, nine of them in an unrelated `CheckoutHandlerInjectTest`, plus the mocking file's own
pre-existing "WC unavailable" test. Isolated, that file was 17/17 green — so the failure looks
like it belongs to whatever file runs next, not to the file that caused it.

**No test in this codebase mocks `WC()`, and none should.** To make a class testable against a
cart, session or customer, put a small `protected` seam in front of the WC call and override it
in a test probe — the pattern `Pickup_Handler::asset_exists()` already established:

```php
protected function wc_cart() { return function_exists( 'WC' ) && WC()->cart ? WC()->cart : null; }
```

The probe overrides `wc_cart()`; the real `WC()` function is never touched, so nothing leaks.

## How to FIND these before CI does — `--order-by=reverse` (s101)

The failure mode of this whole class is that it depends on traversal order, and the default order
is stable, so a polluted test is either always green or always red on a given machine. One flag
changes the order and exposes the dependence:

```bash
rm -f .phpunit.result.cache
./vendor/bin/phpunit --testsuite=Unit --order-by=reverse
```

**Measured in s101: one such run found TWO real defects in code written that same hour**, in a
file whose ordinary run was green — a `wc_add_notice` left to the ambient `function_exists()`
(CI's PHP 7.4 job caught that one first, and it read as a 7.4 incompatibility, which it was not),
and a `$GLOBALS['wp_current_filter']` merely inherited from a sibling test in the same file.

**Always run it with a CONTROL.** `main` itself is currently red in reverse order — 55 failures in
`DadataApiClientTest` and `DadataProviderTest`, because `TranslationHandlerTest` stubs `get_locale`
and `Dadata_Api_Client::current_locale()` branches on `function_exists( 'get_locale' )`. Tracked on
**#606**. Without running the control on `main` you will attribute those to your own branch.

That standing failure has a second consequence worth stating: **the unit suite is green by
alphabetical accident.** `tests/unit/handlers/` sorts last only because it is lowercase; renaming
it to `Handlers/` (which is what every other nested test directory does) reds 55 tests without
touching a line of source.

## PHP 7.4 breaks the "green in plain order" assumption too (#710, 28.09.2026)

The plain `depends,defects` order is stable on PHP 8.x only because PHP 8.0 made `sort` stable. On
PHP 7.4 PHPUnit's suite sorter is unstable and REORDERS the tests inside one class, so a test that
stubs `WC()` / `wc_tax_enabled()` can run before its siblings. The order-wizard bootstrap test did
exactly that (97 errors on the 7.4 leg: `"WC" is not defined nor mocked` in 86 `LocationControllerTest`
tests, 10 `ShippingSettingsTabTest`, one neighbour in its own class), and the `--order-by=reverse`
gate on the 8.1 leg showed the same defect as 320 errors + 3 failures. Fix: the registry got
protected seams (`Orders_Registry::woocommerce()` / `taxes_enabled()`) and the test
overrides them; no `Functions\when( 'WC' )` left. Reproduce a 7.4-only failure with the `php:7.4-cli`
image and a fresh `composer install`, not by guessing.

## Related

- [ci-failing-gate-skips-dependent-jobs](ci-failing-gate-skips-dependent-jobs.md) — this was one of the masked Unit failures
- [reflection-setaccessible-version-guard](reflection-setaccessible-version-guard.md) — another masked Unit failure (PHP-version-specific)
- [the-local-php-is-four-versions-above-the-ci-floor](the-local-php-is-four-versions-above-the-ci-floor.md) — the other "green here, red on CI", by version rather than by order

## Where CI runs it (#2124)

The reverse-order run is its own job in `ci.yml`, `unit-tests-reverse` («Unit Tests, reverse order (PHP 8.1)»),
and `release` waits for it. As a second step of the PHP 8.1 leg it doubled that leg to 11.5 of its 15 minutes
(measured 03.12.2026: one run of the suite takes 3–6 minutes on a GitHub runner, whatever the PHP version —
8.1 was never slower). `tests/unit/CiUnitTestJobsTest.php` holds one run of the suite per job.

## s239 addendum — the reverse-order case

A Brain Monkey stub of a global function that a production path calls conditionally (`wc_date_format`, #1895) persisted in the process and broke later tests only under the reverse execution order (`phpunit.xml` runs `depends,defects`; check both orders). The fix is again `@runTestsInSeparateProcesses` on the class that stubs it.
