# Orchestrating agents with Orca — Woodev Framework Wiki

> **Current authority:** run `orca skills get orchestration` from the installed CLI before lifecycle actions.
> A failed start can leave residual resources: inspect the receipt before retrying. Timeouts and quiet
> terminals are not proof of failure. Settle the dispatch before release or reuse, and follow the
> receipt’s recovery path for uncertain cleanup; historical sections below do not override it.
> Apply the current fleet and dispatch rules in the machine’s shared agent instructions and
> check [provider quota windows](sizing-agent-waves.md) before dispatch.
> Dated recipes and the merchant-site launch example preserve earlier runs. Every live review
> requires a critic from a different lineage, even when both models use the same provider.
> **This article covers direct sessions and the workers of both modes.** Bot mode itself — who owns what, how a save is
> forwarded, the bridge — is in [bot mode](bot-mode.md).
> Compiled reference. Last compiled: 2026-09-06 (s121: closed #779, the last two Orca candidates left
> over from #381's capability sweep — `worktree set --comment`/`--workspace-status`, live-verified and
> adopted; `orca-per-workspace-env`, measured against `orca.yaml` and this project's actual pains, and
> rejected). Earlier passes: s83 (first capability pass), s97, s99, s100.

This project runs inside the Orca app, so Orca's runtime — not raw `git worktree` or an ad-hoc
PTY — is the source of truth for worktrees, agent terminals and multi-agent coordination. This
article records **what we adopted and why**, not how the CLI works.

## The authority rule — never recall a flag

**The `orchestration`, `orca-cli` and `orca-computer-use` skills are installed globally** (s83, via
`orca skills install --skill <name> --agent claude-code`), so they surface in every session on
their own and are the native way in. Invoke the skill; do not recall a flag.

Before that install only `orca-cli` was present, which is why s83 had to fetch the orchestration
guide by hand and why a fresh session would not have known orchestration existed at all. If a
future session cannot see them, re-run that install rather than working around it.

The same guides are also printable, which is useful inside a worker or a script:

```bash
orca skills get orca-cli        # worktrees, terminals, handoffs, built-in browser, artifacts
orca skills get orchestration   # runs, tasks, dispatch, worker_done, ask/reply, gates
```

Flags change between Orca releases. A cached copy in this repo would drift and be wrong in
exactly the way that is hardest to notice. Confirm the app is up with `orca status --json`
first, and pass `--json` on every agent-driven call.

## Worker context and tool availability

A fresh worker starts in its assigned checkout. Verify its path and revision, then follow
Session Start in [AGENTS.md](../../AGENTS.md). Fetch and compare refs while keeping the assigned
revision, including when the base branch advances.
Give the worker the full card and owner decisions using the
[briefing rules](../AGENT-RULES.md#carry-the-full-scope-into-briefs). The parent bot’s memory and
another agent’s project history are separate contexts. Include an approved private pointer in the
brief only when its information is needed for the task.

Check the worker’s actual tool list before relying on an MCP tool. Tool availability can differ
between native terminals and structured workers. For external references, use official documentation
or vendored sources when a documentation connector is unavailable. Follow the
[PHP tooling rule](../AGENT-RULES.md#use-serena-mcp-for-php-source-navigation-required) and any stricter
task requirement. Project guidance and the task brief are sufficient to start without optional memory
search.

Check the launch receipt and session activity through the installed Orca guide. Confirm the
coordinator’s handle before closing worker terminals. Treat a truncated message or an unconfirmed
choice as pending when the action depends on owner approval.

## The adopted worker loop — worker, then a critic of another lineage

The operator's standing shape for substantial work (s83) is **a worker, a critic of another
lineage and an orchestrator**. Nobody reviews their own work. Check the selected provider's
actual quota and reset before dispatch. The example uses the default routine Codex worker.

```bash
orca orchestration run-create --objective "<what this whole batch is for>" --json
orca orchestration task-create --spec "<full brief>" --json
orca orchestration task-create --spec "<full brief>" --deps '["task_<upstream>"]' --json
orca orchestration worker-start --task <task_id> --worktree new-top-level \
  --name <slug> --agent codex --model gpt-6.2-sol --effort medium --setup run --json
orca orchestration check --wait --types worker_done,escalation,question --timeout-ms 900000 --json
orca orchestration worker-release --dispatch <dispatch_id> --json
```

Why this rather than in-process subagents: the worker holds its own context in its own terminal,
and the orchestrator reads only the `worker_done` report. The failure mode the operator named at
the end of s82 — «контекст раздутый, нужна новая сессия» — is caused by pulling every worker's
transcript into the orchestrator's window. This shape does not do that.

`--model` and `--effort` are per-launch and are echoed back in the receipt under
`launch.requested` / `launch.effective`. **Read the receipt** — that is the proof the model you
asked for is the model that started, and it costs nothing.

**Then verify the worker actually began.** The receipt's `stage: input_accepted` only means Orca
handed the text to the terminal. Three of five agents in s83 sat with the prompt queued and
unsubmitted while `worker-show` reported `ready` and `dispatched` — indistinguishable from a
worker thinking hard, and it burned two full wait windows. Read the buffer once, early, and look
for real activity; if the prompt is sitting there as `[Pasted Content N chars]`, submit it with
`orca terminal send --terminal <handle> --text "" --enter --json` (gotcha
`input-accepted-is-not-proof-a-worker-started`).

**Reusing a settled worker for a follow-up** — which is how a critic's findings get fixed by the
agent that wrote the code — needs BOTH flags, not just the handle:

```bash
orca orchestration worker-start --task <new_task_id>   --worktree id:<repoId>::<thatWorkersWorktreePath>   --terminal <handle> --json
```

`--terminal` alone resolves `--worktree` to the coordinator's own worktree and fails with
`terminal_worktree_mismatch`. Note also that `--model`/`--effort` cannot combine with `--terminal`:
a reused terminal keeps the model it launched with, so a follow-up cannot silently change tiers.

Verify provenance before calling anything orchestrated:

```bash
orca orchestration task-list --brief --json
orca orchestration dispatch-show --task <task_id> --json
orca orchestration worker-read --dispatch <dispatch_id> --limit 50 --json
```

`worker-read` returns the worker's actual transcript, not a terminal scrape, when Orca can prove
the session. It is the cheap answer to "did that background agent really return a result" — a
question this project has been burned by before.

## Worktree comment / workspace-status — adopted, verified live (#779, s121)

Two flags on `orca worktree set` sat untried since #381 closed: `--comment` and `--workspace-status`.
Verified on this session's own worktree rather than from help text alone:

```bash
orca worktree set --worktree active --comment "docs(#779,#107): triaging Orca …" --json
orca worktree set --worktree active --workspace-status in-review --json
orca worktree list --json   # both fields showed up here too, not only in `worktree show`
```

Both landed in the worktree's Orca metadata (`comment`, `workspaceStatus`) and are readable from
`worktree list`/`worktree show` from ANY terminal, not only from inside the workspace that set
them — real cross-process visibility, which is exactly the value the card named: today, learning
whether a worker is alive and what it is on costs a `dispatch-show` plus a transcript read; this
costs the operator nothing more than glancing at the workspace list in the Orca UI.

**Bucket: take it.** The wiring:

- **Every brief's worker sets `--comment` at meaningful checkpoints** — start, diagnosis done, fix
  implemented, a gate run, right before `worker_done` — with
  `orca worktree set --worktree active --comment "<short status>" --json`. This is additive to the
  orchestration `heartbeat` message, not a replacement for it: `heartbeat` is the machine-readable
  signal the coordinator's `check --wait` blocks on; `--comment` is the human-readable one the
  operator reads with his own eyes, unprompted, per the card's stated value.
- **`--workspace-status` is the coordinator's to set, not the worker's.** It maps onto the board
  columns (`todo`/`in-progress`/`in-review`/`completed` by default), and a worker updating its own
  card status races the coordinator's own bookkeeping of the same dispatch. This wiki does not
  extend the Orca-worktree card state to replace the GitHub Issues board (§ "What we deliberately
  did not adopt" — `orca linear` was rejected for the identical reason: two trackers is worse than
  one) — `--workspace-status` is local UI polish on top of the existing board, not a second board.

## Two things s114 paid for

**`orca` can vanish from a Bash call's PATH mid-session, and greps swallow the error.** Three
orchestration commands in a row returned NOTHING — not an error, just empty output — because the
shell that ran them resolved no `orca` and the `2>&1 | grep '"ok"'` around each one filtered
`bash: orca: command not found` away. The binary was there the whole time. Resolve it once per
command block and use the absolute path:

```bash
# Windows desktop:
ORCA="/c/Users/maksi/AppData/Local/Programs/orca/resources/bin/orca"
# macOS laptop (the `orca` on PATH is unreadable to an agent shell there — measured s136, see two-machine-setup.md):
# ORCA="/Applications/Orca.app/Contents/Resources/bin/orca"
"$ORCA" orchestration worker-show --dispatch <id> --json
```

And when an orchestration command prints nothing at all, re-run it WITHOUT the grep before
concluding anything about the runtime.

**`agent_prompt_stalled` is recoverable in place — but a settled dispatch is not.** A worker came
back `failed` at stage `dispatch_input` with `last_failure: agent_prompt_stalled`: the brief was
pasted into the agent's prompt box and never submitted. `worker-start --retry-of <dispatch>` was
REFUSED (`cannot retry from Dispatch …`); what worked was `worker-stop` → `task-update --status
ready` → a plain `worker-start` on the same task and the same (still clean) worktree, then
`terminal send --terminal <handle> --text "" --enter` when the fresh dispatch also sat at
`input_accepted` with no heartbeat. After that Enter the transcript showed real tool calls
immediately.

⚠ Writing to a worker's terminal that way makes `worker-release` return `retained`
(`user_takeover`) when the task finishes — expected, not a failure; clean the terminal up with the
worktree at session end.

## Placement — the rule that comes from a real loss

Orca's own guidance is to keep workers in the current worktree and create a new one only when a
concrete filesystem conflict makes sharing unsafe. **In this repo that conflict is routine, so
state it and then create the worktree.** In s82 two agents edited
`class-location-provider-registry.php` at once and a `git checkout --` erased the other's
finished, uncommitted work (gotcha `two-agents-one-file-is-the-orchestrator-s-bug`).

The procedure, which is the orchestrator's job and not the workers':

1. Before starting a wave, name each worker's expected file set.
2. Any two workers whose sets overlap → separate worktrees, or serialize them with `--deps`.
3. Tell each worker which files a parallel worker owns, and that it must **report** an overlap
   rather than coordinate directly.

A worker cannot know what another worker is editing. Dispatching them into the same tree and
hoping is the orchestrator's bug, every time.

**The worktree isolates the checkout, not the filesystem.** A worker can still `cd` into the main
tree, and — the trap that actually fired in s83 — a brief that repeats `CLAUDE.md`'s Serena rule
verbatim points `activate_project` at `D:/Projects/woodev_framework`, so every Serena edit lands in
the main tree while the worker's git work stays in its worktree. Two of three workers hit it. Every
brief must carry **the worker's own worktree path** plus an instruction to verify activation took
(gotcha `serena-activate-path-must-be-the-worker-s-worktree`).

## Worktree layout — configured, not accidental

Agent worktrees live at **`.orca/worktrees/`, inside the project** (operator decision, s83), on the
same volume as the repo. He set it **globally and relatively** in Settings → General → Worktree
directory as `.orca/worktrees`, so every repo gets the same layout inside itself. The per-repo
override is set to the same relative value so the two cannot drift:

```bash
orca project setup-update --setup <repoId> --worktree-base-path .orca/worktrees --json
```

Verified s135 with `orca repo list --json` → `"worktreeBasePath": ".orca/worktrees"` for this repo. The
value is RELATIVE, so it carries to any machine; this example used to show an absolute `D:/…` path
without the leading dot, which was never what was configured.

Passing an empty string does NOT clear a per-repo override — set it to the value you want instead.

**Why same-volume matters:** shared directories are materialised as symlinks on Windows, and
directory symlinks across volumes need Developer Mode or elevation. On macOS `node_modules` is also a symlink (measured s136 and s171);
the shared-directory traps apply there too. `vendor` is copied separately.

**Why inside the repo is safe here — measured, not assumed.** Every gate is path-scoped, so none of
them sees a worktree: phpcs reads `./woodev`, phpstan `paths: woodev`, phpunit `./tests/unit`. With
a worktree in place the main tree still reports phpcs clean, phpstan clean and 2475 unit tests —
not one test double-counted (s83 measurement; the unit suite has grown since — current counts live in `CURRENT-STATE.md`). `/.orca/` is gitignored, and Serena honours that through
`ignore_all_files_in_gitignore: true`, so it does not index them either. The one real cost:
`.wp-env.json` maps the whole repo root (`"woodev-framework": "."`), so worktrees do land inside the
rig container. WordPress will not load them as plugins — those come from explicit mappings — but
each worktree's 76 MB `vendor` copy sits inside the project directory.

**Run jest as a bare `npm run test:js`** — `jest-unit.config.js` scopes `roots` to `tests/js` since
#188, so worktrees are not counted. Never `npx jest`: it scans worktrees wherever they live and loses
the wp-scripts jsdom environment regardless (gotchas `jest-scans-agent-worktrees-inside-the-repo`,
`npx-jest-bypasses-wp-scripts-jsdom`).

## A fresh worktree is gate-capable immediately

Two checked-in files make a new worktree runnable the moment it exists, with **no install step**:

- **`orca.yaml`** → `worktree.sharedDirectories: [node_modules]` — symlinked, so the 658 MB tree is
  never copied. Entries must exist in the primary checkout **and** be gitignored, or Orca skips them
  silently. Keep installs such as `npm ci` away from the symlink and its target. If the shared
  dependencies do not match the assigned lockfile, use an isolated dependency tree for the task.
- **`.worktreeinclude`** → `vendor`, `.mcp.json`, `.wp-env.override.json`,
  `.claude/settings.local.json`, `plugins-reference` — **copied**, so each worktree owns them.
  `plugins-reference` is the donor plugin copies a few tests still read (`DadataProviderTest`, `PickupPointTest`,
  `TestLivePochtaPointSourceTest`, `ApiBaseResponseMessageRedactionTest`, two jest files); without it those
  silently skip. The Yandex/CDEK contract tests no longer need it — they read the committed
  `tests/_fixtures/legacy-v1/` (#1311, s183).

`vendor` must be copied and never shared: Composer bakes `$baseDir = dirname(dirname(__DIR__))` into
its autoloader and PHP resolves a symlink to its real path, so a shared `vendor` makes the classmap
load the primary checkout's sources while the bootstrap loads the worktree's — every class declared
twice (gotcha `sharing-vendor-breaks-composer-autoload-in-a-worktree`).

Measured on a throwaway worktree: **2475 unit / 6112 assertions, 1260 jest (s83, dated), phpstan clean, zero
installs** — against **411 seconds** for a `composer install` there.

## What we deliberately did not adopt

| Surface | Why not |
|---|---|
| `orca artifacts` (public HTML/MD links) | Publishing is gated behind a device setting a human must grant, and we have no audience for a public link. Deliverables stay in `docs-internal/`. |
| `orca automations` (scheduled prompts) | Direct sessions are operator-initiated and need none. [Bot mode](bot-mode.md) is where recurring work lives (each bot's weekday-morning Look around); a weekly disk sweep is only proposed (#1980). |
| `orca linear` | The backlog is GitHub Issues + board №6. Two trackers is worse than one. |
| `orca emulator` (iOS/Android) | No mobile surface in this project. |
| `orca-per-workspace-env` (`environmentRecipes` in `orca.yaml`) | Solves a different problem than the one it was checked against — see below. |

The built-in browser (`orca goto` / `snapshot` / `console` / `network`) was **tried once against
the rig and not adopted.** The argument for it is real — it returns an accessibility tree rather
than screenshots, which is cheaper than the chrome-devtools MCP path, and the operator can watch
it live inside Orca. But the first `snapshot` of a WordPress admin page returned
`runtime_unavailable` ("the Orca runtime closed the connection before responding"). The runtime
recovered on its own and the two live workers were unaffected, so this is one data point, not a
verdict on the feature — it was not investigated further, because debugging the browser while the
same runtime carries running workers is the wrong trade. **Rig verification is a Playwright probe
that logs in by itself** (`admin`/`password`, `CURRENT-STATE.md` → the rig; `npm run test:e2e`) — this
line used to name chrome-devtools MCP, which is no longer the path. Anyone who wants to revisit the
Orca browser should do it with no workers in flight.

**`orca-per-workspace-env` was checked against the three concrete pains named on #779, not against
the feature's own pitch.** The bundled `orca-per-workspace-env` skill guide describes standing up a
disposable REMOTE runtime — a cloud sandbox, VM, or SSH host — per workspace: its own
`environmentRecipes` entry in `orca.yaml`, its own base-image build, a second agent-auth snapshot
layer, cloud billing, and a `create`/`suspend`/`resume`/`destroy` lifecycle (`orca vm recipe doctor`
validates the wiring; this repo's `orca.yaml` has no `environmentRecipes` key today — confirmed by
reading it). None of that overlaps with the pains the card named:

- The 76 MB `vendor` copy per worktree is a LOCAL git-worktree sharing question — Composer bakes an
  absolute `$baseDir` that breaks under a shared/symlinked copy (§ "A fresh worktree is gate-capable
  immediately," above). A per-workspace recipe clones the repo fresh into its OWN remote checkout and
  runs its own `composer install` there; it never touches this machine's worktree at all.
- `.worktreeinclude` is Orca's LOCAL worktree bootstrap mechanism, with no equivalent role in a
  recipe's remote checkout, which starts from a clean clone and its own base-image build.
- `plugins-reference/` being gitignored is a LOCAL rig-fixture gap (a few tests that read donor sources skip without it —
  fixed by adding the path to `.worktreeinclude`, not by moving compute off-machine; the Yandex contract tests are
  fixture-backed since s183).

There is also no adoption case independent of the card: this project runs on two machines, one at a time, with no
cloud account or billing set up for sandboxes, and every worktree decision recorded above went the
OPPOSITE direction on purpose — same-volume placement, a shared `node_modules`, a copied `vendor` —
to keep everything local and cheap. Standing up `orca-per-workspace-env` would mean taking on a cloud
account plus the four-phase image/auth pipeline the skill guide walks through, for a problem this
project does not have.

**Bucket: not for us.**

## What s84 added — three agents, four launch steps, two lying gates

The s83 recipe above is still right. s84 ran twelve dispatches through it and found four things it
did not say.

*(History.)* **Codex was initially critic-only** (operator decision, 21.08.2026) after s84
burned 45% of the weekly Codex allowance in one night; the restriction was lifted on 24.08.2026,
restored on 10.11.2026 (s224) and lifted again on 05.12.2026 — `CLAUDE.md` → Orca carries the live rule.

**Cap rounds per card at two, three at the outside.** s84 put six worker rounds and six critic
passes into #395 and still did not close it. The third REJECT is the signal to stop and hand the
operator the fork, not to brief a fourth round.

**Cap the wave at three agents — on the Windows desktop.** (The MacBook has 64 GB and no fixed agent count. Size its waves by the selected providers' limits. [Sizing a wave](sizing-agent-waves.md).) With six live, free RAM hit 0.4 GB of 15.3 GB and a starting
Codex died on `VirtualAlloc`. Even at three, `composer phpcs` OOM'd for one agent and blamed five
innocent files for another (failed `shell_exec()` syntax checks read as PHPCS internal exceptions),
and jest died with `Fatal process out of memory`. A Codex terminal starts about eleven MCP servers
of its own, so it is much heavier than a Claude one. Release AND close settled workers before the
next wave, not at the end — and note that `worker-release` refuses with
`retained / user_takeover` for any terminal the coordinator wrote to, which is every Codex worker.
Gotcha: `three-agents-is-the-concurrency-cap-on-this-machine`.

> **Superseded s135 (Orca 1.4.200, codex 0.153) — the live recipe is `CLAUDE.md` → Orca, fact 3.**
> `worker-start --agent codex` now launches Codex itself; what blocks it is a Codex DIALOG (update
> prompt → ESC; «Hooks need review» → `3`), after which `worker-start --retry-of … --terminal …`
> re-dispatches into the same terminal. The s84 paragraph below is kept as the history of why.

**Launching Codex takes four steps.** `worker-start --agent codex` produced a bare PowerShell
terminal three times out of four, and the injected brief was executed by the shell as a here-string
until it hit a ParserError. The reliable path is `terminal create --command codex` → ESC the
`codex-update-prompt` that `tui-idle` reports → `dispatch --inject` → `terminal send --text "" --enter`
because the brief arrives as `[Pasted Content N chars]` and sits unsubmitted. After a `worker-stop`
the task goes to `blocked`; `task-update --status ready` before redispatching. Gotcha:
`starting-codex-under-orca-needs-four-steps-not-one`.

**Windows/WSL only: first make the worktree readable if its gitdir is unreadable.**
Native macOS Codex reads the worktree directly (measured s171); do not rewrite its `.git`.
The historical Windows worker’s tool calls execute in a LINUX shell — note the layering, because s107 got it wrong and the operator
corrected it the same day: the TERMINAL Orca creates is PowerShell on Windows (s97,
`orca-terminal-command-bash-lands-in-wsl-on-windows`), while Codex's INTERNAL shell is bash, which
is where `/mnt/d/...` paths come from. A worktree created by Windows git carries `.git` as a file
holding `gitdir: D:/Projects/...`, which Linux git does not treat as absolute: it glues the line
onto the cwd and every git command dies with `fatal: not a git repository: .../D:/Projects/...`.
That is card **#510**, open since s91. The fix is one line, run by the worker itself as its step 0
so it doubles as the anti-fabrication canary — **from the worktree root, with no absolute prefix**,
so the recipe survives a change of runtime setting:

```sh
printf 'gitdir: ../../../../.git/worktrees/<name>
' > .git
git rev-parse --show-toplevel   # must print that same worktree path
```

Measured s107: both gits then read the same worktree, and **Codex is a full worker in a worktree,
not only a critic**. Two further facts from the same session: the `orca` CLI is NOT on the PATH of
Codex's internal shell (one worker consequently sent no `worker_done` and, reading its brief
literally, did no work at all — say in every brief that the WORK is the deliverable and the
lifecycle message is not a precondition for it), yet three other Codex workers reported fine, so do
not build a recipe on either outcome.

**Standing rule, operator 30.08.2026: everything goes through the DEFAULT Orca CLI, and Orca decides
whether that lands in WSL or PowerShell from his settings.** Never route yourself through `wsl ...`,
never `--command bash`, and never probe one shell to conclude something about another — read the
agent's own transcript instead.

Do NOT reach for `worktree.useRelativePaths` instead: it writes an `extensions.relativeWorktrees`
line into the SHARED repo config, and git 2.43 then refuses the entire repository, main checkout
included. Gotcha: `codex-in-wsl-needs-a-relative-gitdir`.

**Two gates read green in a worktree and are not.** (1) *Historical, s84:* five `Contract/Yandex*` tests SKIPPED there
because `plugins-reference/` is gitignored (fixed by `.worktreeinclude`; since s183 / #1311 they read the committed
`tests/_fixtures/legacy-v1/` and run everywhere — a few other tests still skip without `plugins-reference`). (2)
`npm run build` in a worktree can never match CI, because webpack resolves the shared
`node_modules` symlink out of the project and emits `../../../../node_modules/...` module requests,
which changes every content hash. PR #422 went red on assets parity after two agents had
independently measured zero diff. Generated bundles must be rebuilt in the primary checkout
(`git checkout --detach origin/<branch>`, build, push, then `git checkout main`). Gotchas:
`a-worktree-silently-skips-five-contract-tests`, `local-npm-run-build-is-not-assets-parity-evidence`.

**Every brief needs five standing lines.** They earned their place: every agent told about the
memory pressure reported its OOM honestly instead of claiming a green gate, and every agent told
about the CRLF churn left the seven dirty files unstaged.

1. Serena `activate_project` on YOUR worktree — get it from `git rev-parse --show-toplevel`, then
   verify a `find_symbol` result reports a path under it.
2. No install step. `vendor` and `node_modules` are already there.
3. Never `git add -A` — stage by name. (Worktrees were born dirty with seven CRLF-only files until s135 renormalized the blobs.)
4. On the Windows desktop, memory is limited (wave size: [Sizing a wave](sizing-agent-waves.md)). If a gate OOMs, say so and retry once — never report a
   gate green whose aggregate result you never saw, and never substitute `npx jest`.
5. **The WORK and the durable report file are the deliverables.** Every brief gives an absolute
   REPORT FILE path and requires the canary as its first word. If the CLI is unavailable, write
   the report there anyway; the coordinator cannot depend on seeing the worker terminal.
   When mail works, send `worker_done` exactly once with both task and dispatch IDs, an explicit
   outcome and a three-sentence executive summary, then stop.

A sixth line is worth its weight on anything non-trivial: **you are licensed to contradict this
brief; if the code disagrees, the code wins.** In s84 it produced a correction in almost every
report — a third AJAX handler with the same hole, a preflight check that existed but was never
consumed, and a "the brief's baseline is stale" that turned out to be the skipped-test gap above.

## kilo as the critic — the recipe that actually returns an event (s97)

> **The body below this note (from "Status, 28.08.2026" down to the end of this section) is HISTORICAL — the s97 measurement on an
> older Orca. It is superseded by the s200 note directly below, which found `worker-start --agent kilo` working end to end.
> Its "revokes the capability" and "dispatch WITHOUT `--inject`" claims no longer hold on current Orca (s200); keep it only as
> a record of what was tried.**

> **s200 (27.10.2026, Mac, Orca current, kilo 7.8.3): `worker-start --agent kilo` now works end to end** — the
> brief is injected, the critic reads files, runs tests and sends a real `worker_done` (9 critic rounds, none revoked).
> Used when the Claude weekly limit was at 93 % and every worker was Codex: the critic ran
> `kilo/anthropic/claude-sonnet-5.5` on the Kilo Gateway balance (another lineage, not the Claude subscription). `--model`
> still does not reach kilo; it starts on the LAST USED model, so pin it once with a throwaway
> `kilo run -m kilo/anthropic/claude-sonnet-5.5 "Reply PONG"` and check the status bar (`terminal read`). A headless
> `kilo run --auto` critic from the coordinator's shell is refused by the auto-mode classifier («Create Unsafe Agents») —
> go through Orca. Kilo critics report `activity: unknown` in `worker-list`; the terminal watchdog still works.

> **s227 (11-12.11.2026): Gemini 4 Carbon through Kilo was measured as a WORKER on F10 #1689 and is NOT used for our cards.** Launch:
> `worker-start --agent kilo` after pinning the model with `kilo run -m kilo/google/gemini-4-carbon "Reply PONG"` (Kilo Gateway, effort
> medium, kilo 7.8.27). Cost **$27.63** for about 2 h: 22.8 M tokens (10.9 M uncached input, 34.4 M cache read, 175 K output) at a 50 %
> launch discount ($2/$10 per M). For scale, a Fable 5.2 L card is about 3 pp of the $100 Claude weekly (roughly $1 equivalent) and a
> Codex $20 subscription does the same inside one 5 h window. Quality: gate green (9,719 tests) and acceptance met, but the critic
> (Opus 5.5) found 3 Must and 7 Should and about 680 lines (11-14 %) duplicate or dead code; the model said Serena is Claude-only, did
> not use it, and re-implemented framework helpers. Verdict (operator + coordinator): 25-30x the cost of the subscriptions, Sonnet-level
> quality, does not search for existing code. The branch `kalbac/f10-settings-diagnostics` is kept for one fix round (see #1689).

> **Status, 28.08.2026 (s102): Codex is back, the subscription was renewed, and it is the default
> critic again — smoke-tested through Orca, not assumed.** Everything below stays as the FALLBACK
> recipe: it is what you need the day Codex is unreachable again, and every measurement in it was
> paid for once already. Do not delete it, and do not follow it while Codex works.

Codex was unreachable for a stretch (unpaid subscription), and kilo — reached through the same
Kilo Gateway balance — took the critic seat. Getting it to behave as a supervised Orca worker took
a full elimination pass; this is the outcome, so nobody repeats it.

**Orca cannot detect that kilo's TUI accepted a prompt.** `dispatch --inject` types the brief,
kilo receives it and works — and Orca, seeing no signal it recognises, declares
`agent_prompt_stalled`, settles the dispatch as failed and **revokes the capability**. Eight to
twelve seconds later the worker finishes and its `worker_done` is rejected:

```
$ orca orchestration send ... --type worker_done ... --outcome succeeded
Dispatch ctx_c6a9d9f6223a capability is revoked.
```

Reproduced three times. Delivery succeeded every time; detection failed every time. Ruled out by
measurement, not by guessing: `--timeout-ms 240000`, an explicit `terminal wait --for tui-idle`,
a fresh terminal, kilo 7.5.5, `autoupdate: false`, and re-injecting into an already-running
terminal. None of them changes it.

**And it is not the launch method.** The operator created a worktree with the Kilocode agent from
Orca's own UI — the one path an agent cannot take, and therefore the only real control available.
It behaved identically to `worker-start --agent kilo`: recognised as an agent, `--inject` returned
`agent_prompt_stalled`, the worker read the brief, worked 17.7 s, reported correctly, and the
capability had already been revoked. Do not go looking for a better launch incantation.

**The recipe: dispatch WITHOUT `--inject`.** Orca then makes no judgement about delivery, never
revokes the capability, and a real `worker_done` arrives on `check --wait` — verified, payload
free of `_orcaLifecycleRejection`.

```bash
orca terminal create --worktree <sel> --command "kilo --model luna"
orca terminal wait --terminal <H> --for tui-idle --timeout-ms 90000
# READ THE BUFFER. The first send is lost while the welcome screen paints; re-send if the
# prompt box is still empty. Same house rule as Codex: read back after every step.
T=$(orca orchestration task-create --spec "…")
D=$(orca orchestration dispatch --task $T --to <H>)          # <- no --inject
orca terminal send --terminal <H> --text "<brief> + the literal worker_done line carrying $T and $D" --enter
orca orchestration check --wait --types worker_done --timeout-ms 180000
# check replays the oldest FIFO batch until acknowledged:
orca orchestration check --ack <deliveryId> --json
```

**Current lifecycle commands carry BOTH `--task-id` and `--dispatch-id`.** The task-only payload below is historical (s99). The command as written
above delivers the body fine, but Orca answers `Rejected worker_done: worker_done requires taskId`
and wraps the report in a rejection envelope. The findings still arrive and are still readable —
which is exactly why this is easy to miss — but the task never settles. Put the payload in the
literal line you hand the critic:

```bash
orca orchestration send --type worker_done --to dispatch:<D>   --subject "..." --body "<findings>" --task-id <T> --dispatch-id <D> --outcome succeeded
```

**`check --wait` replays the oldest UNACKNOWLEDGED batch first** (s99). Waiting for a new critic's
report will hand you the PREVIOUS one again, verbatim, if you never acked it — and it looks like
the new agent answered instantly with someone else's findings. Check the `subject`, which carries
the task id. Ack with `orca orchestration check --ack <deliveryId>` and wait again.

**`check --wait --json` does not emit one JSON document.** It streams `{"_keepalive":true,...}`
lines every 15 s and the real object last, so `json.load()` on the whole output fails with
"Extra data". Strip the keepalive lines, or parse only the final object.

Four facts that cost time, each measured:

1. **The agent id is `kilo`,** not `kilocode` — Orca's settings label it "Kilocode" but the CLI
   takes the command. `--agent kilocode` → `agent_unconfigured`.
2. **`--model` never reaches kilo.** `worker-start --help` says the flag serves Claude, Codex and
   Cursor; for kilo the receipt returns `launch.effective.model: null`. Pin it with `--command`,
   or put it in Orca → Settings → Agents → Kilocode → Arguments. Without a pin kilo starts on its
   LAST USED model — which is how a worker silently ended up on the `openai/…` route whose OAuth
   token had expired, while `kilo/openai/…` on the Kilo Gateway worked fine. **Always name the
   provider prefix.**
3. **Operator rule: prefer a discounted variant.** `kilo models | grep -i discount`. On
   27.08.2026 there was exactly one, and the status bar confirms it: `GPT-5.6 Sol (50% off)`.
4. **`"autoupdate": false` in `~/.config/kilo/kilo.jsonc`** removes the startup update dialog that
   otherwise swallows the injected brief. Three tasks circuit-broke on it before it was found.

**Cost — the number that actually moved the decision.** The `$0.01–0.03` first recorded here was
a round over a SMALL task. A round over a large PR is **$1.5–3.5**, and across one evening plus one
day (s99) sol-discounted totalled **$10** — half the monthly cost of the operator's Codex
subscription. Operator decision 27.08.2026: **the model is `luna`**, far cheaper even without a
discount. Measure against the bill, not against a per-round estimate taken on the smallest task
that was handy.

## Local qwen through Oh My Pi (`omp`) — a WORKER, never a critic (s142)

> **Status.** On 08.10.2026 the operator moved cheap bounded work to Haiku 5.5 and called the local qwen "not worth it";
> on 25.11.2026 he put it back into the fleet: two local models (qwen3.8 27b dense and 180b MoE) reachable from `kilo`
> and `omp`, **one at a time** (two exhaust the Mac's memory), still a worker only. The s142 measurements below are of the
> 27b model through `omp`.
>
> **History.** The separate Qwen Code subscription (`qwen-code`, qwen4-max) served as a worker or critic.
> A `worker-start` smoke test ran on 25.11.2026. The operator decided on 05.12.2026 to replace it with
> Antigravity / Gemini 4. Qwen Code expired on 13.12.2026. The current roster is `CLAUDE.md` → Orca.

Operator, 28.09.2026: the local **qwen3.8:27b** is a worker only, and it is launched through the
`omp` agent (Oh My Pi), not kilocode. Measured in s142:

- `orca orchestration worker-start --spec "…" --worktree new-top-level --name <slug> --agent omp --json`
  starts it; current `worker-start --help` accepts `--model` for OMP (without `--effort`); the default comes from `~/.omp/agent/config.yml`
  (`modelRoles.default: ollama/qwen3.8:27b-mlx`); `worker-read` shows `provider.model` to confirm.
- It reads a file brief, sends a real `worker_done` (put the absolute Orca CLI path in the brief), and
  contradicts a wrong brief with evidence — it found a card already done on `main` and refused to fake
  a change, and caught a false premise in a gotcha brief.
- It is SLOW: ~20 min for a tests-only check, ~65 min for a 7 KB gotcha. Give it bounded, verifiable,
  non-blocking work (docs, gotchas, small test pins) — never a critic seat and never the critical path.
- It has no Serena; say so in the brief, and verify the card is still open before handing it over.

## Traps

### Added in s144

- **Historical, s144: Codex 0.158.0 failed Orca’s readiness with no flags; that dispatch used a file-report fallback** — gotcha
  `starting-codex-under-orca-needs-four-steps-not-one`, s144 section (also the usage-limit reset recipe).
- **A Codex worker whose gates are green may start writing session docs on its own** (it read `DOCS-SCHEMA.md` and `s143.md`).
  Every brief now says «no session docs — the coordinator owns them».
- **A PR stacked on another PR's branch gets ONE check, not the matrix** (#995/#997/#998 against a non-`main` base) — the workflows
  filter on the `main` base. Full CI arrives only after the lower PR merges and the stacked one is retargeted to `main`.
- **Stacking parked UI work is the cheap answer to file overlap overnight:** #985 → #982 → #991 → #992 each touched the wizard; each
  branch was cut from the one below, workers ran in the PRIMARY checkout (integration available), the coordinator rebuilt bundles and
  ran integration on every branch before its critic.

### Added in s141

- **Orca updates ITSELF mid-session and restarts its runtime** (1.4.212 → 1.4.214 at ~04:00, s141). A
  running `check --wait` died with `runtime_unavailable` / "closed the connection before responding";
  worker terminals survived and `worker-list` read them `unverifiable / restored_unconfirmed`. The
  background waiter must treat a non-JSON / `ok:false` answer as "retry in 20 s", not as a message.
- **A worker that needs the integration suite runs in the PRIMARY checkout** (`--worktree current`) — the
  rig container mounts it, and a worktree cannot run the suite. Worked three times in s141 (#936, #935,
  the #939 fix): the brief names the branch to create, lets it push (the pre-push hook passes there) and
  requires it to finish on a named branch, clean; the coordinator does not touch the tree meanwhile.
- **Codex 0.157.1: `--model`/`--effort` break readiness; launch without them** (fallback: `terminal send`, report as a file) — gotcha
  `starting-codex-under-orca-needs-four-steps-not-one`, s141 section.

### Added in s140

- **A `--types worker_done,…` waiter never wakes on a heartbeat, but Orca still nudges the
  coordinator («You have 1 orchestration message») for EVERY heartbeat.** A second `check` while the
  typed waiter is alive fails (`waiter_exists`), so each nudge costs stop-waiter → check → ack →
  restart. What worked: one background loop that runs `check --wait` WITHOUT `--types`, acks
  delivery batches made only of heartbeats and exits on anything else — it slept through a whole
  wave with no nudge handling.
- **Every worker push of a PHP-only change was refused by the pre-push hook** (bundles never
  reproduce in a worktree). Workers commit and stop; the coordinator pushes
  `git push origin <sha>:refs/heads/<branch>` from the primary checkout. Gotcha
  `local-npm-run-build-is-not-assets-parity-evidence`, s140 section.
- **Claude-subagent critics (the Agent tool) worked as the cross-model gate while Codex is down
  (#926):** Sonnet on an Opus diff, Opus on Sonnet and Fable diffs, resumed with `SendMessage` for the
  fix round. Each ran its own mutations and restored the tree byte-exactly.

### Added in s139 (moved out of the handoff, which is size-gated)

- **Historical s139: a macOS Codex dispatch accepted input but made no progress.**
  A `401 Unauthorized` appeared only in the terminal buffer; the transcript held only the
  injected preamble. `projection.liveness` is the fleet verdict; a PTY-based worker
  observation is not proof that the agent processed its brief. Read the transcript/buffer
  and use positive failure evidence before recovery; inspect the current receipt and guide.
- **`orchestration check` replays the oldest unacknowledged delivery.** Acknowledge processed
  batches so older heartbeats do not hide later reports. s139 also observed malformed
  JSON output; inspect raw output before applying a parser workaround.
- **`orca worktree rm` preserves the worker branch.** Inspect `preservedBranch`; delete it
  separately only after confirming the work is retained elsewhere. After squash merging,
  commit counts alone do not establish that.

- **`terminal wait --for tui-idle` lies.** It counts an open dialog as idle. Check the
  `satisfied` field and read the buffer before sending with `--enter`, or the prompt answers a
  Codex update dialog instead of the task (this already happened once, s82).
- **A `check --wait` timeout is a checkpoint, not a failure.** Coding tasks routinely run 15–60
  minutes. Do not stop, close or restart a worker because it has not reported yet.
- **Ask before assuming a handoff.** «Hand off» / «give this to another agent» means ownership
  transfer, and orchestration lifecycle commands are wrong for it. Supervised orchestration is
  only for when someone actually waits on the result — which is the case for everything in this
  article.
- **Hand a critic a POINTER, never a pasted brief (s100).** Sending a 5.6 KB brief with
  `terminal send --text "<the whole brief>" --enter` reached the PTY and echoed into the
  scrollback, but never submitted — three sends in a row sat unconsumed while kilo's welcome screen
  was still painting. Writing the brief to a scratchpad file and sending a 216-byte
  `Read the file <path> in full and do exactly what it says` submitted first time, every time
  afterwards. Four critics in s100 ran this way; the one exception still needed one re-send.
  **Always read the buffer back:** an idle footer with the welcome tips still visible means the
  prompt was NOT consumed, and re-sending the same one-liner fixes it.
- **Require the canary IN THE REPORT BODY, and say so explicitly (s100).** A brief that says «say
  CANARY as the first word of your report» AND «write `--body` as a single line» conflicts, and the
  critic drops the canary — which reads exactly like the fabrication the canary exists to catch. It
  happened once in s100: the canary was absent, the critic had in fact read the file (it quoted the
  word back when asked), and the review was sound. Cost: one round-trip and a re-verification.
  Word the instruction so the canary survives a one-line body.
- **`worker-release` reporting `retained` still leaves the terminal unusable (s100).** Releasing two
  settled workers returned `state: retained, reason: identity_unproven, processAction: none` — which
  reads as «nothing was touched». Both agent terminals were gone from `terminal list` moments later,
  and the next `worker-start --terminal <that handle>` failed with `terminal_not_writable`. This is a version-bound s100 observation. Today inspect the receipt and terminal identity
  using the installed guide; reuse a proven retained terminal only with a new task/dispatch.
  If a fresh terminal is required, use `--worktree <the exact existing worktree>` and select the agent under the current fleet policy.
- **A fresh worker in an existing worktree needs its brief adjusted.** «You are already activated on
  this worktree» is false for it, and so is «start from origin/main» — its branch is checked out with
  the previous rounds committed. Tell it to read `git log --oneline origin/main..HEAD` first, or it
  may re-derive work that is already there.
- **Do not `worker-release` a dispatch you are still sending work to (s100).** A tiny follow-up sent
  with `terminal send` onto an ALREADY-SETTLED dispatch's ids looks like it works — the worker does
  the job and pushes the commit — but releasing that dispatch revokes its capability, so the later
  `worker_done` comes back as `Rejected worker_done: … capability is revoked`
  (`_orcaLifecycleRejection: dispatch_capability_invalid`). The report body is still readable inside
  the rejection envelope, which is exactly why this is easy to miss. Either create a NEW task and
  dispatch for the follow-up, or hold the release until the worker has reported. Same family as the
  kilo `--inject` revocation, different cause.

### s101 — three traps, all measured

- **`worker-start` can answer `input_accepted` and still not start the worker.** One of three
  died that way: `dispatch-show` reported `status: failed`, `last_failure:
  agent_prompt_stalled`, and a `completed_at` ten seconds after `dispatched_at`. The receipt says
  nothing about it. **Read `dispatch-show` after every `worker-start`**, not the acceptance
  status — I did not, and waited ten minutes on a corpse. Recover with
  `worker-start --retry-of <old ctx>`; it allocates a fresh dispatch on the same task.
- **`check --wait --timeout-ms` above 600000 is pointless from a Bash tool call**, which caps at
  ten minutes and kills the call. Use ≤ 540000 and chain several waits; a timeout is a
  checkpoint, not a failure.
- **Three workers CAN share ONE worktree** — proven twice in s101, six workers total — provided
  their file sets are disjoint AND the brief forbids them git commands and gate runs. The
  coordinator runs the gates. That last clause is what keeps this inside the desktop's three-agent RAM cap:
  the OOM in s84 came from concurrent heavy gate runs, not from the agents themselves.


## Workers in woodev-ru on Homelab

The merchant site woodev.ru is written and published from the `woodev-ru` project on ACEMAGIC (operator decision on #1342, s184).

- Start: `orca orchestration worker-start --task <id> --on Homelab --worktree "id:85e8a518-6f8e-438c-8e49-1275a6c88b22::/home/maksim/Projects/sites/woodev-ru" --agent claude --model claude-sonnet-5-5`.
- The project's own skills do the work: `woodev-docs` (BetterDocs MCP; create with `status: draft`), `woodev-blog-post`
  (WordPress MCP), `woodev-hero-image`. `bd-get-status` returned all capabilities on 16.10.2026.
- That checkout cannot see the framework code: build the facts on the Mac and bring them over as a file — there is no SSH,
  see [a-file-for-homelab-goes-through-orca-terminal-send-and-read-drops-the-last-chunk](../gotchas/a-file-for-homelab-goes-through-orca-terminal-send-and-read-drops-the-last-chunk.md).
- A shell there for reading: `orca terminal create --environment Homelab --worktree path:/home/maksim/Projects/sites/woodev-ru`.
- **Binary files (screenshots) go through the operator's NAS, not the terminal** (s185): the Mac mounts it at `/Volumes/maksim`, Homelab
  reads the same share at `/run/user/1000/gvfs/smb-share:server=routerich.local,share=maksim/`. Doc screenshots live in
  `woodev-docs-media/screens-<date>/` with a `manifest.md` (file → paragraph, alt, caption). Delete macOS `._*` files after copying.
- **Uploading media:** the MCP `woodev-blog/upload-media` takes only a public URL or inline base64, so a worker in the `homelab-ai`
  project (it holds the server access) imports files with `wp media import --alt --caption` and writes `media-ids.tsv` next to the
  manifest. Its worktree: `id:99619f9a-8f81-42e0-954d-473edc24c8e4::/home/maksim/Projects/homelab-ai`.
- **Slug and Yoast fields:** `woodev-seo/get-post-seo` / `update-post-seo` (site plugin `woodev-mcp-adapter` ≥ 1.2.1). Every ability
  checks `edit_post`; for BetterDocs `docs` that needs the BetterDocs article roles, so the MCP user is an Editor AND Editor is in the
  BetterDocs article roles (operator, 17.10.2026). A bare «Permission denied» from `mcp-adapter-execute-ability` is that check failing.
- A production change the auto-mode classifier refuses (a deploy, a role change) goes to the operator as a click, not a workaround.
- **BetterDocs MCP: write with `content_format: blocks`.** `bd-update-doc` with `content_format: html` converts to blocks itself and
  fragmented five LIVE articles for ~3 min in s186. Doc images use the `wp:html` figure shape of the published set, never a link.
- **Watch Homelab workers as `Homelab:term_…`** in `watch-workers.py` — a bare remote handle reads `terminal_handle_stale`.
- When the NAS refuses writes (s186: SMB `Input/output error` on both machines with space free), park binaries on the Mac Desktop
  and leave the import for the operator's morning — the NAS is his device.
- **NAS down, binaries anyway (s187):** base64 the file (or a tar) on the Mac, `terminal send` it to Homelab in 6000-char
  `printf %s '…' >> /tmp/x.b64` chunks, decode there and compare `sha256sum` with the Mac's `shasum -a 256` — a 1.2 MB PNG took
  ~2 min. Then write it with REST from a Homelab script that reads the app password from `woodev-ru/.mcp.json`
  (`/wp-json/wp/v2/media`, `/wp/v2/docs`, `/wp/v2/posts`, BetterDocs abilities at `/wp-json/wp-abilities/v1/abilities/betterdocs/<name>/run`).
  A script copies content byte-exact; an LLM worker calling MCP retypes the payload (s187 Haiku said so itself).
- EDD downloads (product cards) are outside `woodev-mcp-adapter` on purpose and their `_faq_content` meta is not in REST — but a
  card IS editable by us: a `homelab-ai` worker edits `post_content` / meta through its WP-CLI route (backup the field to `/tmp`
  first, change only the named sentence, re-read the public page). Done for download 58107 in s211; the operator asked «а ты это
  не можешь сам сделать?» after I wrote «карточку правишь ты». The product FAQ answers are BetterDocs FAQ entries — a `woodev-ru`
  worker edits them with `bd-update-faq` (answer_format html only).
- **BetterDocs FAQ:** one group per plugin; `betterdocs/attach-faq` puts a `betterdocs/faq` block into a doc, and its section `<h2>`
  is always printed — set `faqSectionText` (default «Frequently Asked Questions»). On a card, the FAQ field takes
  `[betterdocs_faq_list_modern groups="<id>"]`.
- **Yoast social fields set once override later changes** — after a new title/cover rewrite `og_title`/`og_description` via
  `woodev-seo/update-post-seo` and re-check the live `og:` tags.

## Follow-up turns on a Homelab worker (s190)

Once a worker's dispatch has settled, any follow-up instruction sent with `terminal send` is answered IN ITS TERMINAL. A second
`worker_done` is rejected («No recipient or active Dispatch Run»), so the watchdog never fires.

- Wait by diffing the terminal's last `… for Nm Ns · done HH:MM` marker against the value read before sending. A grep for an anchor
  line fails silently once that line scrolls out of the tail, and in s190 it missed two finished workers for about 30 minutes.
- `terminal send` corrupted a payload of about 14 KB of base64. For anything over roughly 8 KB, write a file into the worker's
  worktree in 1500-char chunks with `terminal create --environment Homelab --worktree name:<wt> --command "printf '%s' '<chunk>' >> f"`,
  then compare sha256 before the worker uses it.
- Reading a Homelab report: `terminal create --command "cat <file>"` followed by `terminal read --limit 400`.

## Related

- [Bot mode](bot-mode.md) — the second way of working, beside direct sessions
- [two-agents-one-file-is-the-orchestrator-s-bug](../gotchas/two-agents-one-file-is-the-orchestrator-s-bug.md) — the loss this placement rule exists to prevent
- [codex-shell-sandbox-broken-windows](../gotchas/codex-shell-sandbox-broken-windows.md) — why Codex must be launched in an Orca terminal, not via `codex exec`
- [jest-scans-agent-worktrees-inside-the-repo](../gotchas/jest-scans-agent-worktrees-inside-the-repo.md) — the gotcha Orca worktrees sidestep
- [AGENT-RULES.md](../AGENT-RULES.md) — "Subagent-Driven Execution for Parallelism" points here
