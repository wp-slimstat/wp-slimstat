# Hosting & Cache Safety

Hosting & Cache Safety guarantees that anonymous public HTML pages remain 100% cacheable at edge/page caches (zero `Set-Cookie`, zero `Cache-Control: no-store`, zero `Pragma: no-cache`, zero SQL writes) while client tracking loads cleanly and stays within MySQL query/write/rows-examined regression budgets.

## Sub-features

- `hosting-anon-html` serves anonymous frontend HTML with zero cookies, zero cache-busting headers, and zero PHP notices.
- `hosting-tracker-delivery` injects `wp-slimstat.min.js` and `SlimStatParams` cleanly on default frontend pages.
- `hosting-guard` verifies query counts, writes, option writes, temporary disk tables, rows examined, handler reads, and Jetpack readiness against the pinned WordPress.org release baseline.

## How to get to it (user POV)

- Load any public frontend URL as a logged-out visitor (no cookies) behind a page cache / CDN.
- Confirm the response headers allow caching while the client tracker still records pageviews to `/wp-json/slimstat/v1/hit`.

## Driving it with bin/drive.mjs

Preconditions:

- `node bin/drive.mjs doctor --site <slug>` passes.

- **Anonymous HTML cacheability & tracker delivery (L3).** Run `node bin/drive.mjs page / --site <slug>`. Expect `ok: true`, `status: 200`, `cacheSafe: true`, `setCookie: []`, `phpNotices: []`, `trackerScript` non-null (`wp-slimstat.min.js`), and `slimstatParams` non-null.
- **Repeat-hit zero-unexpected-option-write check (L2).** Run `node bin/drive.mjs hit --site <slug>` twice. Expect the second hit to report `ok: true` and `unexpectedOptionWrites: []` (only the atomic `slimstat_visit_id_counter` counter may advance for a brand-new visit).
- **Full release qualification guard (L5).** On a committed release candidate, run `python3 tests/hosting/guard.py` (or verify the `Hosting compatibility` job on GitHub Actions) and inspect `tests/perf/results/hosting.json`.

## Gotchas

- `tests/hosting/guard.py` builds both the pinned WordPress.org baseline (`tests/hosting/baseline.json`) and `HEAD` in fresh Docker MySQL 8 containers — never point it at a standing devsite.
- If the local host's WP-CLI version differs from an older baseline tag's `tests/check-pot.py` exact pin, run `guard.py` in CI or with WP-CLI 2.12.0 on PATH; never report a missing measurement as passing.
