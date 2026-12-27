---
name: blast-radius
description: "Find what a WP SlimStat change could break somewhere else before it ships, and prove the one fact it is safe because of by running real code. Use for risky diffs (bootstrap, tracker, consent, Query, reports, schema, purge/retention) or 'what could this break'."
disable-model-invocation: true
---

# Blast radius

Adapted from pstack's `blast-radius` (MIT, © 2026 Lauren Tan, <https://github.com/cursor/plugins/tree/main/pstack>; `LICENSE` beside this file) and tailored for WP SlimStat's hidden seams.

Find what a change breaks somewhere else, before it ships. Listing callers is not the job — grep does that in a second. The job is the breakage grep will not show you.

**Who runs it.** For risky changes (when `npm run test:changed -- --dry` flags `Hosting risk: YES`), run this in a fresh subagent given ONLY the diff and test plan — never your own reasoning about why it is safe.

## Don't trust your own writeup

A persuasive writeup can still be wrong. Find the one or two facts the whole change depends on, and prove them as far down this certainty ladder as is cheap:

1. You said so. Worthless on its own.
2. You pointed at the line: a real `file:line`, or WordPress/library source.
3. You showed the bad case cannot reach: walked the failure path step by step.
4. You ran it: a PHPUnit test, `php -r`, `node -e`, or `drive wp` that calls the real code and fails loud if wrong.
5. You reproduced it on a running WordPress: `node bin/drive.mjs` (`page`, `hit`, `browser`).

## Steps

1. **Read the change.** Inspect the full diff (`git diff master...` or `gh pr diff`) — symbols added, changed, deleted, and implicit side effects.
2. **Find the one fact it is safe because of.** Most risky-looking changes hinge on one invariant (for example, *"the new live cache only activates when `wp_using_ext_object_cache()` is true, so shared hosts do +0 `wp_options` writes"*). Prove that fact first.
3. **Look where grep stops.** In WP SlimStat, check these seams:
   - **PHP ↔ JS tracker twins**: `wp-slimstat.js` / `wp-slimstat.min.js` ↔ `src/Tracker/` (`Ajax.php`, `Processor.php`, `Storage.php`, `Utils.php`, `Session.php`) and `SlimStatParams` JSON shape. Did `npm run build` rebuild `wp-slimstat.min.js`?
   - **Anonymous HTML cache safety**: any `Set-Cookie`, `Cache-Control: no-store`, `Pragma`, or SQL write triggered during public `GET /` breaks full-page caches and fails `tests/hosting/guard.py`.
   - **`wp_options` / transient churn**: any transient or option write on the tracking hot path or per-visitor live report path can overload `wp_options` on shared hosts.
   - **Query builder, caching & ID-range pruning (`src/Utils/Query.php`)**: SQL string literal handling, cache-key collisions, historical vs. live split windows, `NetworkMerge::isMerging()` multisite queries, custom DB handles (`$this->db` vs `$GLOBALS['wpdb']`).
   - **Schema / DDL & archive/purge concurrency**: `Schema::alterOnline()` lock timeouts, parent/child consistency in `wp_slim_stats` / `wp_slim_events` / archives, no-FK installs, concurrent live inserts.
   - **PHP 7.4 floor & Free/Pro boundaries**: PHP 7.4 syntax compatibility, production autoloader (`--no-dev -o`) without dev classes, Free booting cleanly without Pro, Pro hooks/filters (`slimstat_*`) preserved.
   - **Third-party plugins & caches**: WP Consent API, CookieYes/Complianz/Real Cookie Banner, WooCommerce, Jetpack readiness, page caches (Nginx FastCGI, Varnish, Cloudflare, LiteSpeed).
4. **Separate confirmed risks from cleared items.** Cite real `file:line` and concrete likelihood/impact for each risk; list what you checked and cleared separately.
5. **Prove the one fact** by running real code (`vendor/bin/phpunit`, `node`, or `node bin/drive.mjs`) and paste the measured result.

## What to hand back

- **What it does** (including non-obvious behavior).
- **The one fact it is safe because of** (state it, rung 1–5 reached, exact proof or `unproven`).
- **Risks** (how it breaks, `file:line`, likelihood/severity, cheapest proof).
- **Cleared** (what was checked and why it holds).
- **Before you merge** (the cheapest regression test or `drive` check that catches the real bug).
