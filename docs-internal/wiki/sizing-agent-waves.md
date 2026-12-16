# Sizing an agent wave

> Compiled reference. Last updated 2026-12-16 for the Mac fleet. On 25.11.2026 the operator replaced the
> Mac's fixed three-worker cap from 10.11.2026 (s224) with quota-based sizing. Use the actual limits
> of the providers and models in the wave.

**This page is the one place the procedure lives.** Every other document points here.

## The rule

- Size every wave from a **current** limit reading, the agents **already running** and the **measured** cost per worker.
- **At the wall** (429 or usage limit reached): stop launches and retries against the exhausted quota
  until the reported reset (operator, 14.11.2026). An eligible provider with free quota can take the work
  if its role and lineage fit. Use the full available quota.
- **At most one Fable run at a time** (operator, s199). When a Fable run fits the fleet policy, check its model-specific weekly window as well.
- **RAM caps are a separate matter and stay:** Windows desktop 2–3 agents
  ([gotcha](../gotchas/three-agents-is-the-concurrency-cap-on-this-machine.md)); Homelab (14 GB) at most 2–3 of ours
  (froze on 22.10.2026). On the Mac, run at most one local model at a time.
- Parallel workers still need disjoint files.

## 1. Read the limit

Check each selected provider and any model-specific windows before dispatch. The
[fleet roster](../../CLAUDE.md#orca--the-runtime-this-session-lives-in) defines the eligible roles.

| Provider | Read the limit | Windows |
|---|---|---|
| **Codex Pro ($100/month), active Mac account** | `orca account list --json` → `result.rateLimits.codex`. Check the cache's `updatedAt` and weekly reset. For a fresher reading use Codex's own rollout `token_count.rate_limits`. | Weekly account window only. Mac cache verified 15.12.2026 with `status: ok`, `planType: prolite`, `session: null` and `weekly.windowMinutes: 10080`. |
| **Codex Plus / Standard Business** | Use the same sources for the selected account. | Five-hour window and any applicable weekly windows. |
| **Antigravity** (`antigravity`) | `agy usage` reports **remaining** percentages and resets. Use `agy models` to verify model variants. | Check the five-hour and weekly figures for the applicable pool. `Gemini Models` and `Claude and GPT models` are separate pools. The quota pool does not change model lineage or role eligibility. |
| **Claude Code** | `orca account list --json` → `result.rateLimits.claude`. Check the cache's `updatedAt` before launch. | Five-hour and weekly windows, shared by all sessions on the account across computers. Check any applicable model-specific window as well. |

OpenAI's [Codex pricing documentation](https://developers.openai.com/codex/pricing) confirms that Pro
has no five-hour limit. For the verified Mac account, size the wave using the weekly window and
respect any actual model-specific limit. If a reading is stale or the account changes, verify the
selected account's current windows before applying this rule.

### Claude usage sources

```bash
claude -p "/usage" 2>/dev/null | grep '^Current'
```

It prints the 5-hour («Current session»), weekly and Fable weekly percentages **used**, each with its reset time.

| Source | Freshness (measured 25.11.2026, Mac) | Use it |
|---|---|---|
| `claude -p "/usage"` | answers at call time with a figure newer than Orca's cache; prints no timestamp. No model call: 0 turns, 0 tokens, about 5 s (Claude Code 2.1.332) | Supplementary reading |
| `orca account list --json` → `result.rateLimits.claude` (`session`, `weekly`, `fableWeekly`, `updatedAt`) | **cached**: read 100–140 s old. Orca's usage-tracking docs: refreshed about every 15 minutes while its window is visible and focused, and on refocus after 5 minutes — an unattended run can be much older | Pre-launch check, with `updatedAt` ([gotcha](../gotchas/orca-account-list-serves-a-cached-rate-limit.md)) |
| a session's status line (`rate_limits.five_hour` / `seven_day` `.used_percentage`) | what that session last received; absent before its first API response, stale while it idles | a glance only |

`claude -p "/usage"` as a scripted command was not found in the documentation (only the status-line page was read), so
treat its output format as unstable. Both computers draw **one** limit: at 22:01 on 25.11.2026 the Mac and Homelab
printed the same percentages. One reading answers for both.

Use the reset time to estimate how much work can finish inside the window.

## 2. Count who is already spending it

On this Mac call the CLI through the app bundle ([why](two-machine-setup.md)):

```bash
ORCA=/Applications/Orca.app/Contents/Resources/bin/orca
$ORCA agent list --state working                          # this Mac, every project
$ORCA agent list --environment Homelab --state working    # Homelab
```

- Count agents sharing the quota you are sizing. Check `--state waiting` and `--state blocked` too.
  Those agents can resume. `done` means idle at its prompt and spends nothing until woken. Account
  for coordinator activity in the margin (step 3).
- `$ORCA worktree ps` (add `--environment Homelab`) shows which project and bot each agent belongs to.
  `$ORCA orchestration worker-list --include-remote --terminal-state active` lists supervised workers only; there is no
  top-level `orca worker-list`.
- **Not visible to Orca:** headless `claude -p` jobs (cron, n8n), Claude sessions outside Orca (a plain terminal, the
  desktop app, claude.ai chat) and the Windows desktop. Only the percentage shows them: if it climbs faster than your
  count explains, size down.
- Homelab unreachable → say so and treat its load as unknown.

## 3. Compute

```text
free     = 100 − used_in_window − margin − sum(cost of each running agent)
workers  = floor(free ÷ cost of one new worker)
```

- Compute for each applicable window and take the smallest result. For the active Codex Pro
  account, start with the weekly window and add any actual model-specific window that applies.
- **Cost** is percentage points in the selected window per worker per task. Match a usable
  measurement by subscription plan, model, effort and task size. Count each running agent at its
  full task cost.
- **Claude calibration only.** The proposed 10-point margin from s245 covered coordinator work,
  reports and whole-number rounding. The s176 weekly planning check used about 15 points per day
  remaining until reset. Calibrate for each plan and window using its own measurements.
- **No finished-task figure for this model yet** (in the window you are computing): launch **one** calibration worker of
  that model first and size the wave after it reports. The same applies while an agent already working has no figure —
  the formula cannot count it.
- **Result 0** is not the wall: launch at most one worker whose work is pushed in small steps (accepted near the cap in
  s226), or wait if the reset is close.

## 4. Measure every wave

1. Before the launch: read the limit, note the time, the reset time and the agents already working.
2. After the last worker of the wave settles: read again.
3. **A delta of 0 is below the reading's resolution, not a cost — never divide by it.** Keep sampling until the reading
   moves or the task ends. Still unchanged when it ends: keep the same «before» reading through the next worker of that
   model, and divide once it moves by all the workers finished since.
4. **Add a row.** Per worker = delta ÷ workers; a mixed-model wave stays one mixed row. A reset inside the interval
   voids that window's delta. Write down every other consumer — it inflates the figure.
5. **Mark whether the row is usable as a cost.** An unfinished task, a lower bound or a zero delta is recorded and
   marked **no**: it never goes into the formula.

These Claude samples and their usability markings describe the plans and models measured at the
time, at effort `high` or lower. A plan or model-generation change voids their use for sizing.
This table has no measured per-worker cost for Codex Pro or Gemini.

| Date | Model | Wave (workers × task) | Δ 5 h | Δ weekly | Per worker | Usable as cost? | Also spending | Source |
|---|---|---|---|---|---|---|---|---|
| — | Haiku 5.5 | — | | | | — | | not measured |
| 25.11.2026 | Sonnet 5.5 | 1 × S docs + research (first 7 min only, before commit and CI) | 2 pp (12 → 14 %) | 0, below resolution (5 → 5 %) | ≥ 2 pp (5 h), lower bound | **no** — unfinished | no other Claude agent `working` at the 4 checks; idle coordinator not excluded | measured s245, this page's own task |
| — | Opus 5.5 | — | | | | — | | not measured |
| 10.11.2026 | Fable 5.2, then a Sonnet fix round | 1 × L (F5, ~17 files, 114 tests) | not recorded | ≈ 3 pp (93 → 96 %); Fable weekly ≈ 4 pp | ≈ 3 pp weekly | yes, weekly only (includes the fix round) | not recorded | [s226](../sessions/s226.md) |
| 26.10.2026 | 2 × Fable | — | limit hit early, no figure | not recorded | — | **no** — no figure | not recorded | s199, coordinator memory |
| 13.10.2026 | whole day, all agents | an intensive day | — | < 20 pp, ~15 average | per day, not per worker | **no** — not per worker | — | operator, s176, coordinator memory |

## Related

- [Orchestrating agents with Orca](orchestrating-agents-with-orca.md) — launch recipes, briefs, worktrees
- [orca-account-list-serves-a-cached-rate-limit](../gotchas/orca-account-list-serves-a-cached-rate-limit.md)
- [three-agents-is-the-concurrency-cap-on-this-machine](../gotchas/three-agents-is-the-concurrency-cap-on-this-machine.md) — the RAM cap of the Windows desktop
- [Two machines](two-machine-setup.md) — per-machine facts
- [CLAUDE.md](../../CLAUDE.md) → Orca — which model takes which task
