# gotcha: generated bundles must be built from the PRIMARY CHECKOUT — a worktree build never matches CI

**Namespace:** `[tooling/parallel-agents]`
**Discovered:** s84 (2026-08-21)

## What happened

A worker changed two shared files under `src/components/`, rebuilt in its worktree, and committed
all six bundles. Its critic then ran the check independently and wrote:

> Ran `npm run build` myself after `generate-class-map.php`:
> `git status --short -- woodev/assets/build/` came back EMPTY — my fresh rebuild reproduced the
> author's committed bundles byte-for-byte across all 6 entries. So the build IS reproducible.

CI disagreed. The `Assets build parity` job on PR #422 failed on exactly ten files — `index.js`
and `index.asset.php` for the five entries that existed then. Two agents had measured parity locally and both were
wrong.

## Root cause: webpack resolves the shared `node_modules` symlink out of the project

`orca.yaml` shares `node_modules` by **symlink** — on macOS too (measured s181, 15.10.2026: `ls -ld node_modules` in an
Orca worktree → `node_modules -> /Users/…/woodev-plugin-framework/node_modules`), so a fresh worktree can run the JS gate without a
658 MB install. Webpack resolves that symlink to its real path, so from inside such a worktree every
module request is emitted relative to a directory *outside* the project:

```text
# built in an Orca worktree
css ../../../../node_modules/css-loader/dist/cjs.js!./src/ui-kit-gallery/style.scss

# built in the primary checkout (what CI does)
css ./node_modules/css-loader/dist/cjs.js!./src/ui-kit-gallery/style.scss
```

Those request strings feed the module identifiers, which feed the content hash in
`index.asset.php`:

```diff
-<?php return array('dependencies' => array(…), 'version' => '037cad0f4683dc063030');
+<?php return array('dependencies' => array(…), 'version' => '6617edf69464dc0f4549');
```

A worktree build is therefore self-consistent — rebuild there and you get no diff, forever — and
permanently different from the root build CI performs.

## What it is NOT — all four ruled out by measurement

| Suspected cause | Measurement |
|---|---|
| Warm webpack/babel cache in the shared `node_modules/.cache` | Deleted it, rebuilt in the worktree → still zero diff there |
| `node_modules` drifted from `package-lock.json` | `@wordpress/scripts` 32.4.0, `webpack` 5.107.2, `@wordpress/components` 32.2.1 — all identical to the lock |
| Line endings (Windows author, Linux CI) | `.gitattributes` already pins `woodev/assets/build/** text eol=lf`, and `git ls-files --eol` confirms `i/lf w/lf` |
| Windows-versus-Linux webpack output | A build in the primary checkout on clean `main` reproduces `main`'s committed bundles byte-for-byte |

The decisive test: checking the branch out at a **detached HEAD in the primary checkout** and
rebuilding produced exactly the ten files CI had flagged.

## ✅ Correct

- **Build generated bundles only in the primary checkout.** This remains the project policy; on macOS,
  first compare a disposable worktree build with the primary checkout before attributing a parity
  difference to symlink resolution. If a worker in a worktree changed
  anything under `src/`, the coordinator rebuilds:

  ```bash
  cd <primary checkout>   # Windows desktop: D:/Projects/woodev_framework; Mac: ~/Projects/woodev-plugin-framework
  git fetch origin && git checkout --detach origin/<branch>
  npm run build
  git add woodev/assets/build/ && git commit
  git push origin HEAD:<branch>
  git checkout main          # the rig serves this tree — always put it back
  ```

  `--detach` works even though the branch is checked out in the worktree; a normal `git checkout`
  of it would be refused.
- **When the primary checkout cannot be switched (the rig is serving it), build in the worktree from a REAL `node_modules`**
  (s181, PR #1288: CI parity red → green with this): replace the symlink with an APFS clone and rebuild —

  ```bash
  rm node_modules && cp -c -R <primary>/node_modules ./node_modules   # ~20 s, copy-on-write
  npm run build && git add woodev/assets/build && git commit && git push
  ```

  The pre-push hook then also reproduces the bundles. Remove the worktree through Orca afterwards (the clone is gitignored).
- **A local `npm run build` is never parity evidence.** Say "CI will decide", and treat the
  `Assets build parity` job as the only authority.
- Always run the **full** `npm run build`. `control-field.js` and `location-picker-field.js` are
  shared UI-kit modules imported by every entry bundle (eight at 2.0.22), so a single-entry build
  (`npm run build:settings`) silently desyncs the others.

## The second failure mode: built, but never COMMITTED (s133)

The variant above is "the worktree's build output is wrong". s133 hit the other one, and it looks
identical from the outside: **a worker ran `npm run build`, the output was fine, and it simply never
staged the result.** Its `worker_done` honestly listed `build` among its green gates — because
building IS what it had been asked to verify — and `Assets build parity` went red anyway.

The evidence was sitting in the worktree the whole time and only surfaced when removing it:

```
Failed to delete worktree at …/s133-829-badges.
 M woodev/assets/build/shipping-orders-page/index.js
 M woodev/assets/build/shipping-orders-page/style-index.css
 …plus the seven CRLF-only files a fresh worktree started dirty with until s135
```

Two consequences:

- **A brief that says "run `npm run build`" is not enough** — a worker that touches `src/` must be
  told the built bundles are COMMITTED artefacts, or told not to build at all and to leave the
  rebuild to the coordinator in the primary checkout. The second is better, and it is what this
  gotcha already recommends.
- **`orca worktree rm` without `--force` is a useful audit.** It refuses on a dirty worktree and
  prints exactly what was left behind — read that list before forcing it away, since it is the last
  moment anyone can see what the worker did not commit.

## s140: the pre-push hook makes this a PUSH blocker, not only a parity trap

Since #871 `.githooks/pre-push` rebuilds the bundles whenever a push touches `src/` or `woodev/` and
refuses if they differ. In a worktree they always differ, so **every worker push of a PHP-only change
is refused** — three workers hit it in one session. One pushed with `--no-verify`, which skips the
catalogue gates too. The working recipe: the worker commits, restores `woodev/assets/build`, and does
NOT push; the coordinator pushes that commit from the PRIMARY checkout, where the hook runs honestly:
`git push origin <sha>:refs/heads/<branch>` (the branch itself is checked out in the worktree, so the
primary cannot check it out). Say this in every brief; forbid `--no-verify` by name.

s182 (15.10.2026, #247): a change to `package.json` also counts as a build input, so the hook fired for a worker that touched no
`src/`; the worker stopped and asked, and the coordinator — having missed the question for hours — pushed with `--no-verify`,
breaking the rule above (CI's `assets` job was green, so no harm, but the catalogue gates were skipped). The brief template must
carry the sha-push recipe; the coordinator follows it too.

## s230: one src change, TWO bundles — `settings-page` is imported by `ui-kit-gallery`

`src/ui-kit-gallery/app.js` imports `settings-page`, so a change under `src/settings-page/` also changes the `ui-kit-gallery` bundle.
A worker that rebuilt and committed only the `settings-page` bundle left the pre-push hook refusing in the primary checkout too.
Commit **both** bundles (or let the coordinator run the full `npm run build` there). A brief for a settings-page change names both.

## Which pushes build in a worktree (#1057, #2118)

`pre-push` in a linked worktree builds only when a bundle input changed: `src/`, `package.json`, `package-lock.json`,
`tsconfig.json`, or a `woodev/` file that `src/` imports (`bundle_imports` in the hook; `tests/js/pre-push-hook.test.js`
fails when the list and the imports differ). Any other change to a hand-written css/js under `woodev/` runs `lint:min`:
`.min` files are minified one by one, so unlike the bundles a worktree answers for them as CI does — run
`npm run build:min` there and commit the result.

For the msgid side of the same restored-build trap, see
[lint-i18n-sources-reads-the-built-bundle-so-a-restored-build-hides-missing-js-msgids](lint-i18n-sources-reads-the-built-bundle-so-a-restored-build-hides-missing-js-msgids.md).

## Related

- [sharing-vendor-breaks-composer-autoload-in-a-worktree](sharing-vendor-breaks-composer-autoload-in-a-worktree.md) — the same symlink-resolution mechanism, one layer down: Composer bakes `$baseDir` and PHP resolves the link too
- [a-worktree-silently-skips-five-contract-tests](a-worktree-silently-skips-five-contract-tests.md) — the other gate that reads green in a worktree and is not
- [jest-scans-agent-worktrees-inside-the-repo](jest-scans-agent-worktrees-inside-the-repo.md) — the other JS-tooling trap worktrees create
