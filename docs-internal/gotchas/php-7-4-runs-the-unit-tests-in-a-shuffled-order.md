# Gotcha: [testing/php-versions] PHP 7.4 runs the unit tests in a shuffled order, and any added test reshuffles it

> Tags: PHPUnit, test isolation | Session: card #2182, main CI fix

## What happens

`main` goes red on PHP 7.4 alone, in a test nobody touched, right after a PR that only added an
unrelated test file (#2207: `MappingListsTest`, «2 is identical to 0»). Every other PHP version is
green, and the test passes on its own on 7.4 too.

## Root cause

`phpunit.xml` sets `executionOrder="depends,defects"`, and `TestSuiteSorter` sorts with `usort()`.
Below PHP 8.0 `usort()` is not stable, so with no result cache (all weights equal) tests run in an
interleaved order that changes whenever the number of tests changes. A latent leak then lands in
front of its victim. Here it was the static `WP_Query::$ids` of the unit suite's query stand-in.

## Fix

❌ reset the static only in the tests that write it.

✅ reset it where a fixture starts: `Mappings_Harness::__construct()` empties the stand-in.

Reproduce on any PHP by running writer and reader together:
`./vendor/bin/phpunit tests/unit/Marketplace/Admin/Mappings --filter 'MappingArticlePreviewTest|MappingListsTest'`.
For the 7.4 order itself, run the whole suite in `php:7.4-cli` with `--log-junit`.

## Related

- [a-frozen-packing-digest-differs-on-php-7-4-because-usort-is-not-stable.md](a-frozen-packing-digest-differs-on-php-7-4-because-usort-is-not-stable.md) — the same unstable sort, in product code
- [phpunit-defects-cache-hides-cross-test-session-leaks.md](phpunit-defects-cache-hides-cross-test-session-leaks.md) — order hiding a leak the other way
