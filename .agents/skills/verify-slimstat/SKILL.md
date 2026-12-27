---
name: verify-slimstat
description: Plan, run, and prove checks for a WP SlimStat change on a real WordPress using bin/drive.mjs and the feature map. Use before coding any change (to write its test plan), after coding (to prove it live), and when writing a PR body or final report.
---

# Verify WP SlimStat

The owner is not the checker. Every change ends with evidence the agent gathered itself against the real plugin and WordPress stack, at the cheapest level that observes the behavior.

## The routine

1. **Plan before coding** (in chat, keep plans out of the repo):
   - **Goal in plain words**: 1–3 sentences on the problem and smallest expected change.
   - **Test plan**: 2–6 checks, each naming what it proves, its level (`L1`–`L5`), exact command, and "pass when". Check [`features/README.md`](features/README.md) for the mapped routes and cheapest checks.
   - **For a bug**: reproduce it first (failing unit test or failing `drive` / DB check before changing product code).
   - **Stop conditions**: anything that changes schema, `wp_options` write frequency, anonymous-HTML cacheability, or release qualification.
   - **Open questions**: settle observable facts by running a quick check; ask the owner only product/preference decisions in plain terms with an example and recommendation.
2. **Build** the smallest fix/change.
3. **Run every check in the plan** starting from the cheapest level (`L1` → `L4`).
   - Run `node bin/drive.mjs doctor` before driving a site.
   - A check that could not run is marked **Inconclusive** with the reason, never ticked.
   - A failed check you do not own stays an open box marked **Failed** so CI stays red.
4. **Preflight before pushing**: run `npm run preflight` (or `npm run test:changed` while iterating).
5. **Blast radius on risky changes**: if `npm run test:changed -- --dry` flags **Hosting risk: YES** (bootstrap, tracker, consent, `Query.php`, reports, schema, purge/retention, migrations), run `.agents/skills/blast-radius/SKILL.md` in a fresh read-only subagent with the diff and test plan.
6. **PR body & final report**: fill all five sections of `.github/pull_request_template.md`, ticking only checks you actually ran and citing measured outputs.

## Levels (use the cheapest level that sees the behavior)

| Level | Command | Speed | What it proves |
|---|---|---|---|
| **L1** | `npm run test:changed` / `npm run preflight` | seconds | PHP logic, SQL builder shapes, JS consent/heatmap/queue logic, PHPStan, compat, packaging |
| **L2** | `node bin/drive.mjs hit`, `wp`, `option`, `state`; `wp --file tests/Integration/*-mysql.php` | ~1–5 s | Real MySQL inserts/queries, `wp_options` write budgets, purge/DDL safety, stored settings, report SQL parity |
| **L3** | `node bin/drive.mjs page <path>` (plain HTTP, no browser) | <1 s | Anonymous-HTML cache safety (0 `Set-Cookie`, no `no-store`/`Pragma`), `wp-slimstat.min.js` + `SlimStatParams` injection, PHP notices |
| **L4** | `node bin/drive.mjs browser <path> [--as admin]` (headless Chromium) | 2–10 s | Admin report async AJAX loading, chart rendering, consent banner UI, zero console/network errors, screenshots |
| **L5** | Full Playwright E2E / `python3 tests/hosting/guard.py` / GitHub nightly & release workflows | 5–20 min | Multi-WP matrix, Jetpack readiness, full hosting regression counters against pinned WP.org baseline |

## Launch and doctor

On this dev server, `bin/drive.mjs` automatically discovers a devsite bound to this checkout (preferring a disposable site like `slimstat-perf`, otherwise `slimstat`) and uses its local loopback URL (`http://localhost:<port>`). Pass `--site <slug>` or `--site http://localhost:<port>` to target a specific site explicitly. Never point `drive` at production or unrelated plugins.

Always start a live session with:

```bash
node bin/drive.mjs doctor [--site slimstat-perf]
```

`doctor` verifies:
1. `wp-slimstat.min.js` is built and newer than `wp-slimstat.js` (catches forgotten `npm run build`).
2. Home page returns HTTP `200`.
3. `wp-slimstat` is active and reports its version, WP version, PHP version, and object-cache state.
4. `wp_slim_stats` and `wp_slim_events` tables exist with row counts.
5. Recent `debug.log` lines have zero SlimStat PHP Fatals/Warnings/Notices (if `debug.log` is absent, `doctor` warns so PHP log silence is reported as inconclusive).

If a feature file in `features/` no longer matches the real plugin, fix that file in the same PR (or run `.agents/skills/maintain-verification-skill/SKILL.md` after large merges).

## Drive commands

Run `node bin/drive.mjs --help` or `node bin/drive.mjs <cmd> --help` for full flags. Every command outputs one JSON object on stdout and exits `0` on pass, `1` on failure (with `error` and `fix`), `2` on usage error.

```bash
# Readiness
node bin/drive.mjs doctor --site slimstat-perf

# L3: anonymous HTML cacheability + tracker delivery
node bin/drive.mjs page / --site slimstat-perf

# L2: real REST or AJAX tracking hit + DB row readback + wp_options write delta (auto-cleans synthetic row)
node bin/drive.mjs hit --site slimstat-perf
node bin/drive.mjs hit --transport ajax --site slimstat-perf

# L2: real WordPress / MySQL eval and live DB scripts
node bin/drive.mjs option slimstat_options --site slimstat-perf
node bin/drive.mjs wp --file tests/report-summary-counts-db-test.php --site slimstat-perf
node bin/drive.mjs wp --file tests/Integration/purge-selection-mysql.php --site slimstat-perf

# L2: safe option snapshot & verified restore
node bin/drive.mjs state save before --site slimstat-perf
node bin/drive.mjs state restore before --site slimstat-perf

# L4: headless Chromium (auto-closes browser cleanly in finally)
node bin/drive.mjs browser /wp-admin/admin.php?page=slimview2 --as admin \
  --wait-selector ".inside" --screenshot overview --site slimstat-perf
```

## Evidence

- Every `drive` run appends a JSON record to `tests/e2e/out/proof/<branch>/drive.jsonl`; HTML captures sit in `pages/` and screenshots in `screenshots/` beside it. Git-ignored and **never deleted by cleanup**.
- Exercise the real user path (real HTTP, real REST/AJAX tracking, real admin screen), not internal setters.
- Verify side effects alongside visible output (for tracking: exact inserted `wp_slim_stats` row and `optionWrites: []`; for settings: read back via `drive option`).
- Label every claim in the final report **measured** (a command showed it), **inferred**, or **guessed**.

## Cleanup

Leave any shared or disposable site clean after testing:

```bash
node bin/drive.mjs state save before --site <slug>
# ... run checks that change slimstat_* options ...
node bin/drive.mjs state restore before --site <slug>   # requires verified: true
```

- `drive hit` deletes its own synthetic `wp_slim_stats` row by default (pass `--keep` only when a later step needs it, then delete it).
- `drive browser` closes Chromium in `finally` on every run — never kill processes by name.
- Cleanup removes test rows and restores options; it **never** deletes `tests/e2e/out/proof/<branch>/`.
- When sharing a devsite URL with the owner, always give the local loopback URL (`http://localhost:<port>`).

## PR body & final report

Use the five sections in `.github/pull_request_template.md`: `Why`, `What changed`, `Scope`, `Blast radius`, `Verification`.
`CI / Required checks` runs `node bin/check-pr-body.mjs` on PRs: draft PRs only need the five non-empty sections; ready-for-review PRs fail if any section is empty or any checkbox in `Verification` is left unticked.
