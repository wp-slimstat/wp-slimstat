# Reports & Charts

Reports & Charts renders SlimStat's admin analytics dashboards (`slimview1`–`slimview6`), loading fast HTML shells and fetching widget batches asynchronously via `slimstat_load_reports` with accurate counts, charts, and filters.

## Sub-features

- `reports-async-shell` returns the authenticated admin HTML shell quickly while deferring widget queries to AJAX.
- `reports-batch-ajax` returns valid non-empty HTML for every requested widget ID in `slimstat_load_reports`.
- `reports-charts` renders time-series charts with accurate bucket alignment and comparison periods.
- `reports-sql-accuracy` matches exact database counts across summary, acquisition, goals/funnels, and ID-range-pruned queries.

## How to get to it (user POV)

- Open **SlimStat → Real-time** (`slimview1`), **Overview** (`slimview2`), **Audience** (`slimview3`), **Site Analysis** (`slimview4`), **Traffic Sources** (`slimview5`), or **Goals & Funnels** (`slimview6`) in `wp-admin`.
- Change date ranges or column filters in the top filter bar and reload or refresh widgets.

## Driving it with bin/drive.mjs

Preconditions:

- `node bin/drive.mjs doctor --site <slug>` passes and `slim_stats` contains seeded history (for scale/pruning checks, use `slimstat-perf` with 1.5M rows).

- **SQL summary & acquisition parity (L2).** Run `node bin/drive.mjs wp --file tests/report-summary-counts-db-test.php --site <slug>` and `node bin/drive.mjs wp --file tests/acquisition-reports-db-test.php --site <slug>`. Expect exit `0` and all assertions passing.
- **XSS output escaping gate (L2).** Run `node bin/drive.mjs wp --file tests/reports-output-escaping-test.php --site <slug>`. Expect `PASS`.
- **Render Overview screen with live AJAX widgets (L4).** Run `node bin/drive.mjs browser "/wp-admin/admin.php?page=slimview2" --as admin --wait-selector ".slimstat-report-content, .inside" --requests-filter "admin-ajax.php" --screenshot overview --site <slug>`. Expect `ok: true`, `status: 200`, `consoleErrors: []`, `failedRequests: []`, and HTTP `200` AJAX batch calls in `matchedRequests`.
- **Render Audience / Site / Traffic tabs (L4).** Repeat `browser` on `slimview3`, `slimview4`, and `slimview5` when changing shared report queries or chart rendering.

## Gotchas

- `wp_slim_stats` date ranges with zero rows render `p.nodata` empty states; use a seeded site (`slimstat-perf`) when verifying non-empty tables, charts, or ID-range pruning (`>= 50,000` rows required for pruning to activate).
- External object caching (`wp_using_ext_object_cache()`) enables the 60s live cache layer; pass manual refresh or flush cache when testing cold SQL execution.
