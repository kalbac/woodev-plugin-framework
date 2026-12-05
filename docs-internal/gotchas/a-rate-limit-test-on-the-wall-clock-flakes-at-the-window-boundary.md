# A rate-limit test on the wall clock flakes when its loop crosses the window boundary

**Namespace:** `[testing/unit]` · **Discovered:** s207 (2026-10-31), card #1528

## What happens

`Rest_Rate_Limit_Trait` puts the window id — `floor( now / window )` — into the storage key. A test that fires
`max + 1` requests on the real clock gets a SECOND budget if the loop crosses a minute boundary, so all of them pass:
`ScriptHandlerRateLimitTest` failed on `main` with «61 is identical to 60» and stopped the 2.0.18 release run. The same
code is green on a rerun, so it reads as noise.

## ❌ Wrong

```php
class Probe extends \Woodev_Script_Handler {} // counts requests on time()
```

## ✅ Correct

```php
class Probe extends \Woodev_Script_Handler {
	public $now = 1000000;

	protected function rate_limit_now(): int {
		return $this->now; // move it by hand to test a rollover
	}
}
```

Freeze `rate_limit_now()` in EVERY test double that keeps the real `is_rate_limited()` and counts more than one
request. Do not give the property a «null = real clock» fallback: the tests that forget to set it are the flaky ones.

## Related

- [an-absence-needle-of-digits-can-occur-in-a-timestamp-or-random-id](an-absence-needle-of-digits-can-occur-in-a-timestamp-or-random-id.md) — another clock-dependent unit flake.
- [a-test-helper-that-saves-a-global-twice-restores-its-own-fake](a-test-helper-that-saves-a-global-twice-restores-its-own-fake.md) — the other way these rate-limit tests have failed.
