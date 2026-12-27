# Tracking

Tracking records real visitor pageviews and follow-up interactions into `wp_slim_stats` via REST or admin-ajax transport without slowing down page delivery or churning `wp_options`.

## Sub-features

- `track-rest` records a signed pageview via `/wp-json/slimstat/v1/hit` and returns `<id>.<sha256>`.
- `track-ajax` records a signed pageview via `/wp-admin/admin-ajax.php` (`action=slimtrack`) when REST is unavailable or configured to AJAX.
- `track-zero-option-writes` stores a normal pageview with zero `wp_options` / transient writes on a healthy site.
- `track-browser-pageview` fires a real client tracking request when an anonymous visitor loads a public page.

## How to get to it (user POV)

- Visit any public WordPress page as a logged-out visitor while `javascript_mode` is `on` (default).
- Trigger client tracking via REST (`/wp-json/slimstat/v1/hit`) or AJAX (`/wp-admin/admin-ajax.php`).
- Inspect recorded hits under **SlimStat → Real-time** (`admin.php?page=slimview1`).

## Driving it with bin/drive.mjs

Preconditions:

- `node bin/drive.mjs doctor --site <slug>` passes (`plugin`, `tables`, `bundle` green).
- `javascript_mode` is `on` and tracking is enabled in `slimstat_options`.

- **REST tracking + DB readback + option write check.** Run `node bin/drive.mjs hit --site <slug>`. Expect `ok: true`, `status: 200`, `insertedId > 0`, `storedRow.resource` matching the requested path, `unexpectedOptionWrites: []` (the atomic `slimstat_visit_id_counter` increment is expected for a new visit), and `cleanedUp: true`.
- **AJAX fallback tracking.** Run `node bin/drive.mjs hit --transport ajax --site <slug>`. Expect `ok: true`, `status: 200`, `insertedId > 0`, `storedRow.id === insertedId`, and `unexpectedOptionWrites: []`.
- **Browser end-to-end hit.** Run `node bin/drive.mjs browser / --requests-filter slimstat/v1/hit --wait-ms 1500 --site <slug>`. Expect `ok: true`, `consoleErrors: []`, `failedRequests: []`, and at least one HTTP `200` POST in `matchedRequests`.

## Gotchas

- `hit` cleans up its own synthetic `wp_slim_stats` row by default; pass `--keep` only when a follow-up check needs to read the row, and delete it afterward.
- On a fresh site where DB-IP has never downloaded yet, the very first tracking hit may record one diagnostic option (`slimstat_geoip_error`); subsequent hits must have `optionWrites: []`.
- Logged-in administrators may be excluded if `ignore_wp_users` or `ignore_capabilities` is enabled — always drive public tracking checks as `visitor`, not `--as admin`.
