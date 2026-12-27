# WP SlimStat verification map

This directory is the maintained source for verifying the user-facing behavior of WP SlimStat. Read this index before driving a site, then follow the matching feature file.

## Baseline preconditions

- Use a local devsite bound to this checkout (prefer a disposable site such as `slimstat-perf`, or `slimstat` for read-only / state-restored checks).
- Run `node bin/drive.mjs doctor --site <slug>` and require `bundle`, `http`, `plugin`, and `tables` checks to pass.
- Save options with `node bin/drive.mjs state save before --site <slug>` before any check that changes `slimstat_*` settings, and restore with `state restore before` afterward (`verified: true`).
- Never target `/srv/cookiehold` or any remote production site.

## Driving conventions

- Start from the cheapest level (`L1` → `L4`) that observes the behavior.
- Treat commands as literal and always pass `--site <slug>` explicitly when more than one SlimStat devsite exists.
- Prefer ARIA roles/names (`--click-role`, `--click-name`) or stable IDs/classes over brittle layout selectors.
- Never remove `tests/e2e/out/proof/<branch>/` during cleanup; proof artifacts must survive teardown.

## Proof and skip reporting

- Record the feature ID, command, and measured fields (for example `cacheSafe: true`, `optionWrites: []`, `insertedId: 2549762`).
- Report an unreachable feature with the attempted command and unmet precondition (`verified-unreachable`), never as passed.
- Do not weaken a check or skip a precondition to make a journey pass; record seed/environment gaps under the feature's `Gotchas`.

## Feature entry contract

Each feature file starts with an H1 title and one summary paragraph, followed by exactly four H2 sections in this order:

1. `Sub-features` — short IDs with one line per behavior.
2. `How to get to it (user POV)` — every user-facing entry point.
3. `Driving it with bin/drive.mjs` — `Preconditions:` plus labeled bullets pairing user actions, exact commands, and observable results.
4. `Gotchas` — traps that invalidate or waste a verification run.

## Features

- [Tracking](./tracking.md) covers anonymous frontend pageviews via REST and AJAX, DB row verification, exclusions, and zero `wp_options` churn.
- [Consent & GDPR](./consent-gdpr.md) covers GDPR banner rendering, anonymous vs. PII tracking, and WP Consent API integration.
- [Reports & Charts](./reports-and-charts.md) covers async admin report shells, `slimstat_load_reports` batch AJAX, date filters, charts, and SQL accuracy.
- [Purge & Retention](./purge-and-retention.md) covers bounded archive/purge cleanup, live retention, and WordPress privacy export/erasure.
- [Hosting & Cache Safety](./hosting-cache-safety.md) covers full-page cacheability on anonymous HTML, tracker delivery, and `tests/hosting/guard.py` release counters.
- [Settings & Migrations](./settings-and-migrations.md) covers admin settings persistence, schema/index migrations, and clean activation/uninstall.
