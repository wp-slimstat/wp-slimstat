# Purge & Retention

Purge & Retention archives or deletes expired analytics history in bounded batches without locking out live tracking or losing child events, and supports WordPress privacy export and erasure.

## Sub-features

- `purge-bounded-batch` archives/deletes old pageviews and events within the handler-read ceiling without losing retained rows.
- `purge-archive-copy` copies parent and child records to archive tables safely before deletion when `auto_purge_delete` is `off`.
- `privacy-export` exports visitor data across both live and archive tables cleanly.
- `privacy-erasure` erases matching personal data in bounded pages without timeout or orphan rows.

## How to get to it (user POV)

- Configure retention days and archive mode under **SlimStat → Settings → Maintenance** (`admin.php?page=slimconfig&tab=4`).
- Run WordPress **Tools → Export Personal Data** and **Tools → Erase Personal Data**.
- Background cleanup runs via scheduled WP-Cron (`wp_slimstat_purge`).

## Driving it with bin/drive.mjs

Preconditions:

- `node bin/drive.mjs doctor --site <slug>` passes on a disposable site (never run destructive purge tests against a site with data you want to keep).

- **Bounded archive/purge real-MySQL proof (L2).** Run `node bin/drive.mjs wp --file tests/Integration/purge-mysql.php --site <slug>` and `node bin/drive.mjs wp --file tests/Integration/purge-selection-mysql.php --site <slug>`. Expect exit `0` and all retained-row fingerprint + handler-read ceiling checks passing.
- **Privacy export & erasure real-MySQL proof (L2).** Run `node bin/drive.mjs wp --file tests/Integration/privacy-export-mysql.php --site <slug>` and `node bin/drive.mjs wp --file tests/Integration/data-eraser-mysql.php --site <slug>`. Expect exit `0` and clean assertions.

## Gotchas

- Never add an unverified `LIMIT` to parent deletes alone; archive copy/delete sets, live mutable rows, archive-key collisions, and child events must stay consistent (see `tests/hosting/README.md`).
- Always back up or use a disposable devsite before running purge integration scripts.
