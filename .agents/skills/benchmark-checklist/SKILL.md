---
name: benchmark-checklist
description: "Vet a WP SlimStat performance measurement (limiter, tuning, physics limits, error rate, 5x alternating repeatability, end-to-end relevance, and proof the work ran) before reporting a speedup or regression. Use whenever benchmarking tracking, reports, queries, or migrations."
disable-model-invocation: true
---

# Benchmark checklist

Adapted from pstack's `benchmark-checklist` (MIT, © 2026 Lauren Tan, <https://github.com/cursor/plugins/tree/main/pstack>; `LICENSE` in `../blast-radius/LICENSE`).

Use this before reporting any WP SlimStat before/after speedup, regression, or k6 / SQL timing claim. Answer every question from measured runs, never guesses.

For a quick ballpark, one run is acceptable — still check questions 4 and 7 and label it a single run. Never make an architectural choice or team report from a single ballpark run.

## Before you run anything

- Write down the exact claim you want to test (e.g. *"30d Overview AJAX cold latency drops at p50 on 1.5M chronological v6 rows"*).
- Read the benchmark script (`tests/hosting/load.js`, `tests/bench/lib/seeder.php`, `tests/perf/`). Know what it times, counts, and ignores.
- Check host load (`uptime`, `nproc`) and database buffer state (cold vs. warm InnoDB buffer pool, external object cache on vs. off). Use a disposable site (such as `slimstat-perf`, `http://localhost:<port>`), never a shared standing site.

## The seven questions

1. **Why not double? (Name the limiter.)** Profile in a separate unmeasured run (`EXPLAIN ANALYZE`, query log, CPU/I/O) and map the bottleneck to source. Watch the load generator too (`k6` / `curl` / PHP-FPM workers).
2. **Was it tuned? (Production parity.)** Match production flags, chronological data shape (`tests/bench/lib/verify-seed.php`), realistic cardinality (`tests/bench/seed-profile-v6.json`), and identical cache state on both sides. Keep shared-host (`wp_using_ext_object_cache() === false`) and Redis/Memcached results clearly separated.
3. **Did it break limits? (Sanity math.)** Check rows examined vs. table size, time saved vs. prior component share. An impossible speedup usually means a cache hit, empty date range, or rejected request.
4. **Did it error? (Count failures + verify parity.)** Verify HTTP status, every requested widget ID returned non-empty HTML (`tests/hosting/load.js` `admin-ajax` check), exact tracked-row count, and semantic report-answer parity (zero count/value drift).
5. **Does it reproduce? (Repeat & alternate.)** Run at least 5 iterations alternating A/B (or clearly separate cold vs. warm runs) and report median and range/p95. A gap smaller than run-to-run noise is no measurable difference.
6. **Does it matter? (End-to-end relevance.)** Pair every micro-benchmark (e.g. `Utils::getSearchTerms()`) with real end-to-end HTTP TTFB / AJAX / tracking throughput so the share of total user wait time is clear.
7. **Did it even happen? (Confirm real work ran.)** Confirm queries hit MySQL (not a stale transient or empty table), rows were actually inserted/read, and responses were consumed.

## Report format

- Lead with the verdict: **faster**, **slower**, **no measurable difference**, or **inconclusive**.
- Give metric + unit + dataset size + cache state + run count + median/p95/range + named limiter.
- Never fold a missing or errored run into a passing summary; mark it **inconclusive** and name the gap.
