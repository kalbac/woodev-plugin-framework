# CLAUDE.md — entry point for Claude Code

> **Read [AGENTS.md](AGENTS.md) first.** It carries the rules every agent follows: session
> start/end protocol, coding principles, conventions, the gotcha rule, the backlog rule.
> This file adds only what is **specific to Claude Code** — the MCP tooling and where to look
> things up. Nothing here restates AGENTS.md; if the two ever disagree, AGENTS.md wins.

## Serena MCP — mandatory for PHP

**Never use `Read` on a `.php` file.** Serena has the codebase pre-indexed and answers
symbolically — faster and more accurate than a raw file read.

**This is enforced, not best-effort (operator decision, s60):**

1. Verify at session start that Serena's tools are present (including deferred ones).
2. If they are missing — **report to the operator before any PHP work**. Do not silently fall back
   to `Read`; that is how sessions s45–s59 drifted.
3. Activate by **path**, not by name: `activate_project` with `git rev-parse --show-toplevel`
   (`D:/Projects/woodev_framework` on the Windows desktop; the Mac has its own). A worker in its own
   worktree must activate on ITS OWN path, and verify it took by checking that a `find_symbol`
   result reports a path under that worktree — otherwise its Serena edits land in the main tree
   while its git work happens in the worktree, and the work splits silently across two checkouts
   (gotcha `serena-activate-path-must-be-the-worker-s-worktree`, s83).
4. **Repeat this rule in every subagent brief that touches PHP — with the brief's own path
   substituted.** A rule that does not travel into delegated work is not in force (s68); a rule
   that travels with the wrong path is worse than absent (s83).

| Task | Tool |
|------|------|
| Find a class / function / method | `find_symbol` |
| Understand a file's structure | `get_symbols_overview` |
| Find who uses a symbol | `find_referencing_symbols` |
| Search a pattern across the codebase | `search_for_pattern` |
| Read source | `read_file` |
| Edit a function body | `replace_symbol_body` |
| Add code around a symbol | `insert_after_symbol` / `insert_before_symbol` |

`Read`/`Edit`/`Write` remain correct for non-source files (markdown, JSON, YAML, `.env`) — **and
for the directories Serena is configured to ignore: `tests/**`, `website/**`, `.github/**`, `.ai/**`,
`.serena/**`, `.claude/**`** (`.serena/project.yml` → `ignored_paths`). A symbolic call there fails
with `… while the path is ignored`, so the built-in tools are the ONLY tool and using them is not a
rule violation. **Say this in any brief that touches test files** — omitting it sends the worker
looking for a Serena route that does not exist (s105, again in s112).

Dashboard: <http://localhost:24282/dashboard> · Docs: <https://oraios.github.io/serena/> ·
Known traps: gotchas `serena-replace-content-eol-flip`, `serena-index-vs-git-worktree`.

## Context7 MCP — before writing against any external API

Fetches current documentation for a library or framework instead of relying on training data.
Use it whenever the task touches WooCommerce, WordPress, React, wp-scripts, jest or any vendored
dependency — **read the reference before writing the implementation**, never recall an API
signature that is reachable.

Package: `@upstash/context7-mcp`.

## Orca — the runtime this session lives in

Sessions run inside the Orca app, so Orca owns worktrees, agent terminals and multi-agent
coordination. **Substantial work goes through Orca orchestration, and nobody accepts their own
work.** The same fleet serves [bot mode](docs-internal/wiki/bot-mode.md), which runs beside direct
sessions.

**Fleet for 1–2 months from 15.12.2026**

| Role | Provider and model |
|---|---|
| Default agent and implementation | **Codex Pro ($100/month), `gpt-6.2-sol`** at medium effort for routine work and high for hard work or coordination. `gpt-6-luna` at low effort is an option for lightweight work. Any Astra model requires explicit operator approval. |
| Alternate implementation | **Gemini 4 via Antigravity** (`antigravity`). Hydrogen medium for lightweight work, Neon medium for routine work, and Neon high or Carbon high for hard work. |
| Independent review | **Gemini 4 via Antigravity** is the standard critic for Codex. **Codex** can review Gemini. Claude-written work requires review by Codex or Gemini 4. Every critic must be from a different model lineage than the author. Nobody reviews their own work. |
| Claude ($20/month) | Active for orchestration and occasional independent review of work from another lineage. See `~/.agents/AGENTS.md` for implementation exceptions across providers and dispatch rules. |
| Optional local capacity | **qwen3.8** 27b / 180b via `kilo`/`omp`, worker only. Run one local model at a time on the Mac. |

The canonical Mac fleet policy is in `~/.agents/AGENTS.md`. Verify IDs with `orca agent models --agent codex` and `agy models`. Pass the base model ID and effort
separately in Orca. The active Mac Codex Pro account has a weekly quota only.
[Check applicable quotas and resets before dispatch](docs-internal/wiki/sizing-agent-waves.md).

Qwen Code expired on 13.12.2026. Pay-per-token gateways are excluded for routine cards.

**History.** On 05.12.2026 Claude was primary and Codex ceased to be critic-only. Earlier defaults
were Luna and GPT-6.1 Sol for hard work (01.10.2026), Sol for images (18.10.2026) and one Fable 5.2
run at a time for hard work (29.08.2026).

**Effort ceiling (operator, 06.09.2026).** Routine use stays at `high` or below. `max` and `ultra`
require a task-specific reason. The operator must explicitly request Ultracode or `max` on a Fable run.
One Ultracode run used a five-hour window in five minutes.

**The price of one astra round is MEASURED, s122 (06.09.2026)** (old generation; 6.x luna/sol not measured) — same brief, same diff, same
`high` effort, one after the other:

| | luna | astra |
|---|---|---|
| Δ session (5 h window) | **+4 pp** | **+36 pp** |
| Δ weekly | ~0 | **+6 pp** |
| tokens (both threads) | 7.28 M | 3.68 M |
| wall clock | ~25 min | ~10 min |

So astra cost **~9× the budget of luna for the same task while using HALF the tokens and a third
of the time** — roughly **15–20× per token**. One astra review ≈ **6 % of the week**. It also
found materially more (the `false`-casts-to-`""` hole, the JS half of the boundary), so the
premium buys real depth — it is simply not something to spend by reflex.

⚠ **`orca account list` serves a CACHED number — check `updatedAt` before believing it.** Read
straight after the astra round it still said 4 %/73 %; the true figure was 40 %/79 %, and Orca
caught up minutes later. Codex's own rollout carries the authoritative value in its
`token_count` event's `rate_limits` (under Orca's HOME:
`codex-runtime-home/home/sessions/` in Orca's app-data directory — `%APPDATA%/orca/` on Windows).
Gotcha
`orca-account-list-serves-a-cached-rate-limit`.

**Two caps:**

- **Wave size** (operator, 25.11.2026). The Mac has no fixed agent count. Size each wave by the limits
  of the providers and models it uses. The Windows desktop has a RAM cap of 2–3 agents
  (gotcha `three-agents-is-the-concurrency-cap-on-this-machine`). Parallel workers need disjoint files.
  [Sizing a wave](docs-internal/wiki/sizing-agent-waves.md).
- **2–3 rounds per card**, after which a card needs decomposition or an operator decision rather
  than a fourth blind round. This is process discipline. s88 is the worked example: three rounds on
  #458 failed, the fourth was licensed only by the operator settling Rule 7c, and it landed.

The `orchestration` and `orca-cli` skills are installed globally, so they surface on their own —
invoke them rather than recalling a flag. Their guides are version-matched to the binary; a flag
remembered from a previous release is a guess. Recipe, placement rules and the traps that cost s83
real time: `docs-internal/wiki/orchestrating-agents-with-orca.md`.

Five project facts no skill knows, because they are ours:

1. **A fresh worktree needs NO install step.** `orca.yaml` shares `node_modules`,
   `.worktreeinclude` copies `vendor`, `plugins-reference` and the local config. Never put "run
   composer install and npm ci" in a brief — it is stale and wastes a worker's lap.
2. **Every subagent brief carries the WORKER's own worktree path** for Serena `activate_project`,
   never this repo's root, and requires the worker to verify the activation took. Copying the path
   from this file is how s83 split two workers' edits into the wrong tree, silently.
3. **`input_accepted` is not proof a worker started, and a Codex start can fail on a DIALOG.**
   Measured s135 (Orca 1.4.200, codex 0.153): `worker-start --agent codex` launches Codex fine but
   returns `failed / agent_prompt_blocked` when Codex opens its update prompt (answer: ESC — never
   Enter, which means «Update now») or its «Hooks need review» prompt (answer: the digit `3`,
   «continue without trusting»; a digit selects AND confirms). Clear it, then
   `worker-start --task <task> --retry-of <failed dispatch> --terminal <handle> --worktree <that terminal’s worktree>`.
   `current` means the coordinator’s tree; inspect the failed receipt and the installed
   orchestration guide before recovery.
   A retry while a dialog is still up fails `agent_unconfigured`. Read the buffer back after every
   step (gotcha `starting-codex-under-orca-needs-four-steps-not-one`).
4. **Size the wave** — see the caps above.
5. **A worker's green gate is not this tree's green gate.** A worktree can skip tests the primary
   checkout runs, and its `npm run build` can never match CI's. Generated bundles are built in the
   PRIMARY CHECKOUT only (gotchas `a-worktree-silently-skips-five-contract-tests`,
   `local-npm-run-build-is-not-assets-parity-evidence`). And `phpunit.xml` sets
   `executionOrder="depends,defects"`, so `rm -f .phpunit.result.cache` before every measurement or
   two runs of the same tree disagree.

Codex is launched through Orca (fact 3), never through `codex exec` — gotcha
`codex-shell-sandbox-broken-windows`.

## Where to look things up

| Question | File |
|---|---|
| What did the last session leave me? | `docs-internal/next-session-prompt.md` |
| What state is the project in? | `docs-internal/CURRENT-STATE.md` |
| How does bot mode work beside this one? | `docs-internal/wiki/bot-mode.md` |
| Has this trap been hit before? | `docs-internal/GOTCHAS.md` (topic map) → `gotcha-index/{topic}.md` → `gotchas/{slug}.md` |
| Where does this responsibility live? | `docs-internal/wiki/architecture.md` |
| Why was it built this way? | `docs-internal/adr/` |
| What may I break? | `docs-internal/adr/005-platform-v2-clean-break-policy.md` |
| How do I write a doc here? | `docs-internal/DOCS-SCHEMA.md` |
| Workflow + architecture rules | `docs-internal/AGENT-RULES.md` |
| Everything else | `docs-internal/DOCS-INDEX.md` |

## Claude Code specifics worth knowing here

- **JS tests must run from bash, not PowerShell** — a bare `npm run test:js` is correct by default
  now (`jest-unit.config.js` scopes `roots`), but PowerShell still drops any flag forwarded to an
  npm script, so a targeted run (`--testPathPattern`, etc.) silently loses it there (gotcha
  `powershell-drops-the-roots-flag-from-the-jest-command`).
- **Rig probes go to the scratchpad, never into the repo** — a stray probe file once rode along in
  a commit.
- **Hand a Codex critic a POINTER and an absolute REPORT FILE path.** Write the brief to a
  scratchpad file and send "read this file and do what it says"; require the canary as the
  report file’s first word. The durable file remains the deliverable if lifecycle mail fails.
  Send a three-sentence `worker_done` body with both task and dispatch IDs when the CLI works.
  Inputs over 32k use a file (`a-codex-bundle-over-32k-needs-a-file-and-an-in-file-canary`).
  A relative `.git` pointer is needed only when Windows-created paths are unreadable to the
  worker’s own Linux tool shell; native macOS reads this worktree directly
  (`codex-in-wsl-needs-a-relative-gitdir`; macOS measured s171).
