# A scheduler double that subtracts `time()` records a delay one second short

**Namespace:** `[testing/unit]` · **Discovered:** card #1813 (2026-12-05)

## What happens

A job calls `as_schedule_single_action( time() + $delay, … )` and the double records `$when - time()`. When the second ticks
between the two reads the double records `$delay - 1`, so an exact assertion fails with «29 is identical to 30». It hit
`ExportBatchRunnerTest` on one PHP version of a docs-only PR and was green everywhere else.

## ❌ Wrong

```php
return $fake->add( $hook, $args, 'single', $when - time(), $group ); // on a running clock
```

## ✅ Correct

`Fake_Action_Scheduler::install()` freezes `time()` for the whole test, so exact delay assertions are safe with it:

```php
Functions\when( 'time' )->justReturn( time() );
```

`time` must be listed in `patchwork.json` → `redefinable-internals`, or Brain Monkey cannot replace it. Under the frozen
clock a loop that waits for `time()` to advance never ends: use `usleep()` for a real wait, or re-stub `time` to move it.

A double of your own that does not freeze the clock needs `assertEqualsWithDelta()`.

## Related

- [a-rate-limit-test-on-the-wall-clock-flakes-at-the-window-boundary](a-rate-limit-test-on-the-wall-clock-flakes-at-the-window-boundary.md) — another flake of a test on the running clock.
