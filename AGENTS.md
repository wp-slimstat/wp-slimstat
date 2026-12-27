# WP SlimStat

Web analytics plugin for WordPress, by VeronaLabs.

This is the single agent instructions file for this repository. Do not add a
separate `CLAUDE.md`.

## Verification workflow

Read [`.agents/skills/verify-slimstat/SKILL.md`](.agents/skills/verify-slimstat/SKILL.md)
before coding any change, and read
[the hosting checks](tests/hosting/README.md#before-every-release) before
changing bootstrap, tracking, reporting, storage, scheduled work, or delivery.

1. **Plan before coding** (in chat; keep plans out of the repo): state the goal,
   2–6 concrete checks (`L1`–`L5` command + pass criteria), and for any change to
   bootstrap/tracking/reporting/storage/delivery state **which requests run the
   code, how often it can write, and the failure case**.
2. **Reproduce bugs first** with the narrowest behavioral test (PHPUnit or JS)
   or live `bin/drive.mjs` check before changing product code. Test observable
   behavior, not internal implementation details or regexes over source text.
3. **Iterate fast locally:**
   - `npm run test:changed` — runs source/compat checks, related PHPUnit suites,
     and related JS tests for your git diff, and lists at-risk live-DB checks
     and Playwright specs without launching slow browsers (`-- --dry` prints the
     plan; `-- --browser` runs at-risk E2E specs).
   - `php bin/run-source-checks.php` — 137 standalone PHP compat/safety checks
     in parallel (~2–3 s, PHP 7.4-safe).
   - `npm run test:js` — all standalone Node behavioral tests in parallel.
   - `composer test:unit` / `composer test:integration` / `composer phpstan`.
   - `composer verify:autoloader` — verifies the production `--no-dev -o`
     classmap and restores the dev autoloader automatically.
   - `npm run preflight` — full fail-fast local check mirroring PR CI before
     pushing.
4. **Prove it on a real WordPress with `bin/drive.mjs`** (use the cheapest level
   that observes the behavior):
   - `node bin/drive.mjs doctor [--site <slug>]` — bundle freshness, HTTP 200,
     plugin active, DB tables, `debug.log`.
   - `node bin/drive.mjs page /` (L3) — anonymous-HTML cache safety (0
     `Set-Cookie`, no `no-store`/`Pragma`), tracker script, `SlimStatParams`,
     PHP notices.
   - `node bin/drive.mjs hit [--transport rest|ajax]` (L2) — real tracking POST,
     `id.checksum` verification, `wp_slim_stats` readback, `wp_options` write
     delta (`optionWrites: []`), and automatic row cleanup.
   - `node bin/drive.mjs state save before` / `state restore before` (L2) —
     verified option snapshot/restore.
   - `node bin/drive.mjs browser <path> --as admin --screenshot <name>` (L4) —
     headless Chromium with console/network error capture.
   - Evidence is logged automatically to `tests/e2e/out/proof/<branch>/drive.jsonl`
     and survives cleanup.
5. **Risky changes & benchmarks:**
   - When `npm run test:changed -- --dry` flags `Hosting risk: YES`, follow
     [`.agents/skills/blast-radius/SKILL.md`](.agents/skills/blast-radius/SKILL.md)
     in a fresh subagent to prove the one safety fact by running real code.
   - When reporting performance changes, follow
     [`.agents/skills/benchmark-checklist/SKILL.md`](.agents/skills/benchmark-checklist/SKILL.md).
6. **PR body contract:** Fill all five sections of
   [`.github/pull_request_template.md`](.github/pull_request_template.md)
   (`Why`, `What changed`, `Scope`, `Blast radius`, `Verification`). `CI / Required checks`
   runs `node bin/check-pr-body.mjs`: draft PRs need the five sections; ready PRs
   require zero unticked boxes in `Verification` (mark unrun checks
   `Inconclusive: …` in plain text).

## CI tiers & release safety

- **Pull requests (fast ~2–4 min):** path-filtered `JS checks`, `PHP checks`
  (PHP 8.1 & 8.4 PHPUnit + PHPStan + parallel source checks + real-MySQL WP
  verification), `Package` (autoloader, scoper, POT), conditional `Hosting compatibility`
  when risky paths change, and one `Required checks` aggregator.
- **Nightly (`nightly.yml`):** PHP 8.5 unit tests, full multi-WP Playwright E2E,
  k6 load tests, and 100k-row `EXPLAIN` scan-budget gate; auto-files/comments on
  a GitHub issue when red.
- **Release / `master` push (`ci.yml` + `main.yml`):** full PHP 7.4–8.4 matrix,
  PHPStan, WP 5.6 / PHP 7.4 minimum compatibility, blocking Tier 2 escaping +
  E2E lanes, and `Hosting compatibility` (`python3 tests/hosting/guard.py`).
  Tag deployment (`main.yml`) requires a green exact-SHA push run and verified
  hosting artifact (`qualify-deploy.py`).

Use disposable sites for integration, purge, and load tests. On a committed
release candidate run `python3 tests/hosting/guard.py` (or verify CI's
`Hosting compatibility` job). Report the stable tag, both commits, counters,
failed or skipped checks, and remaining live checks. A missing measurement
blocks release. Keep the failing evidence and fix the cause.

## Conventions

- **PHP 7.4 floor** for runtime code (`src/`, `admin/`, `wp-slimstat.php`,
  `uninstall.php`). Run `npm run build` whenever `wp-slimstat.js` changes so
  `wp-slimstat.min.js` stays in sync.
- **No `wp_options` churn** on tracking or live report hot paths; external
  object-cache layers must gate on `wp_using_ext_object_cache()`.
- **Schema changes** must route through `Schema::alterOnline()` with bounded
  lock timeouts and real-MySQL proof (`tests/Integration/schema-online-mysql.php`).
- **Opt-in qualification harness:** historical v6 oracle/seal/rehearsal
  self-tests live under `composer test:qualification` (and run in CI only when
  `tests/docker/**`, `tests/oracle/**`, or `tests/bench/**` change).
