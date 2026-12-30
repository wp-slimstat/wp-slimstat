# Hosting qualification

These are local qualification instructions, not provider approval. Use disposable
databases only. Never point load, retention or E2E tests at the shared Local site.

## Before every release

Use a clean checkout with full history and tags. Run the same Free checks as CI
with Python 3.9+, Docker, PHP 8.2 (mysqli, mbstring, zip, 512 MB), Composer 2,
WP-CLI 2.12, curl, rsync, zip and unzip.

```sh
composer test:source-level
python3 tests/hosting/guard.py
```

The runner builds ZIPs from the published tag and commit pinned in
`tests/hosting/baseline.json` and committed HEAD. Before each release, verify
the pin against the last WordPress.org release and update it explicitly when
that published release changes. A newer tag cannot replace this baseline;
a moved tag, identical commit or same-version reinstall fails qualification.
Deployment downloads the hosting artifact from the exact push run and attempt
and verifies its baseline, candidate and upgrade versions before publishing.
Both sites start from the
same pinned WordPress download, on separate databases in a new MySQL 8 container.
No existing site or database is accepted. Archive `tests/perf/results/hosting.json`
with the release review. It contains the commits, ZIP hashes and individual
counters. Keep failed attempts. A missing sample or failed run blocks release.

1. **Anonymous HTML.** Only core's theme cache is warmed before activation.
   The first and repeat default pages must load the client tracker with no
   SQL writes, Set-Cookie, Cache-Control or Pragma. This covers the page
   response. The separate tracking request deliberately stores a pageview.
2. **Tracking.** Eight signed AJAX requests must produce eight distinct rows
   under fresh defaults, then eight more with explicit banner consent.
   With cron spawning disabled, debug off and DB-IP missing, the candidate
   must record no GeoIP diagnostic before consent and exactly one after consent.
   Older stable tags that allow GeoIP by default must write one diagnostic
   in each run. Later hits allow the atomic visit counter. Check that the
   first GeoIP download is due promptly and maintenance still initializes.
3. **Database work.** Compare each request and an authenticated live report
   (including CLI bootstrap) over 10,000 old rows and two active visits. Check
   answers including a long read. No increase in writes, option writes or
   temporary disk tables is allowed. Queries may increase by the greater of
   two or 10%. Rows examined and total Handler_read_* each allow the greater
   of 20 or 10%. These internal review limits are independent of host policy.
   Investigate the SQL and plan on failure. Review any budget change separately.
4. **Jetpack.** The pinned real Jetpack ZIP runs in three distinct local cases:
   explicit [offline mode](https://jetpack.com/support/offline-mode/) with
   `JETPACK_DEV_DEBUG=true`, a disconnected negative control, and synthetic
   registration that exercises the real readiness API without an account.
   Each case restores the same database and original plugin files before Free
   activation or an in-place upgrade. The paired Pro runner repeats these cases
   with Free active. Both runners check the state before and after the operation
   and a real authenticated admin request. External WordPress HTTP is blocked;
   no tunnel, remote registration or WordPress.com account is used. Evidence
   records the Jetpack version and ZIP hash, each mode's states, and
   `genuine_connected: false`. Performance thresholds are unchanged.
   These local checks cannot verify account authorization, remote callbacks or
   connected services. A genuinely connected staging site is still required
   before public release: record readiness before and after activation and
   upgrade, exact Free/Pro/Jetpack versions, date and remote-service checks.
   If no connected site is available, mark that gate **NOT VERIFIED**; a local
   pass must never be reported as a connected-site pass. Keep tokens out of logs.
5. **Release evidence.** Link the artifact and staging result in the release
   review. Check the exact merged commit's push run within 24 hours before
   tagging. Deployment requires the Hosting compatibility job and both its
   measurement and upload steps to have succeeded. Rerun after changes.

### Review the affected paths

- Inspect new option and transient writes, including autoload, retries and
  diagnostics. Sanitize before comparing. Bound repeated writes by elapsed
  time or a meaningful change. Extend `tests/tracker-option-write-budget-test.php`
  and preserve the persistent-cache-only rate limit. Recheck bots, scanners,
  HEAD, robots, favicon and prefetch behavior in the #448 E2E cases each release.
- Route schema changes through `Schema::alterOnline()`. Prove bounded lock
  timeout and retry behavior with a mutation. Verify archive correctness and
  bounded selection in `tests/Integration/purge-{mysql,selection-mysql}.php`.
- Keep report caches, query budgets and the dashboard queue tests passing.
  At most three report requests run at once. Offscreen widgets wait until
  near the viewport when IntersectionObserver is available.
- For tracking inserts, migrations or report queries also run
  `bash tests/docker/verify-change.sh <before-ref> HEAD`. Retain the blind
  comparison, raw counters and answer checks. Run a matched null control
  before making timing claims. A single live report cannot cover all SQL.

## Historical baseline and extended pilot comparisons

The primary comparisons are **Free 5.5.0 versus the Free 6+ candidate** and
**Pro 2.0.0 versus the Pro 3+ candidate**. Run Free alone and each matching
Free+Pro pair separately. The current development build is an additional
regression control, not a substitute for the released-version baseline.

Free 5.5.0's WordPress.org ZIP is pinned in `tests/docker/arms.sha256`:
`36d146b212046da027498ea745b1eb70935c9d64f378b4145697c695ba9f73b9`.
The available Pro 2.0.0 reconstruction is from tag commit
`8750d781009a95817809109430ea7b37f45e9039`, ZIP SHA256
`7d97d8dd75c52466aceb9bf434640c302a1d762533e8cc687fc929bc18594ed8`.
It is a tagged-source reconstruction, not verified customer-download bytes.
Retain this limitation in every report that uses it.

Use the vintage installer's native tables. `prepare-vintage.php` copies the
shared columns of the first million synthetic pageviews and their events from
the disposable `wordpress` corpus into an empty `tests-v550` installation.
Back up that fixture before benchmarking, then restore the identical data for
each arm and upgrade through the candidate's normal migration path. Record
schema/index differences and distinguish corrected metrics from regressions.

Before either PR, require exact-artifact Plugin Check static and runtime scans
and i18n verification. Keep raw findings visible; exclusions, policy exceptions
or unverified dependency findings are not a zero-warning pass.

## Proposed pilot (requires provider acceptance)

* Free client tracking (`javascript_mode=on`), REST transport; record AJAX fallback
  separately. Leave bypass transport disabled for this pilot.
* Keep each existing site's consent, exclusions and identity settings. Record them
  in the private manifest; do not export secrets, license keys or personal data.
* Proposed live retention: 30 days, **only after an operator reviews and explicitly
  saves that value**. The existing 420-day default and stored upgrade choices remain.
* Keep archive mode enabled unless the operator explicitly chooses irreversible
  expiry after backing up/exporting history. Archive mode moves history; it does
  not bound total storage. Existing archives are never removed by this pilot.
* Disable heatmap capture for the initial pilot. Previously retained heatmaps still
  need cleanup; disabling capture does not erase or exempt them. The selector
  dictionary has a separate lifetime.
* Automatic table optimization is off unless the operator enables it with the
  provider's agreement. Deletion normally makes pages reusable inside the database;
  it does not guarantee an immediate reduction in the filesystem allocation.
* Reverting retention or archive settings affects subsequent cleanup only. It
  cannot recover data that was explicitly deleted.

There is no automatic preset or settings migration. A retention interval cannot
promise a byte limit under arbitrary traffic. Provider workload and size limits
remain an external acceptance requirement.

## Early caches

Exclude the actual site-prefixed `/request/{hash}/` bypass path (registered only
when the Ad-blocker bypass tracking method is selected), `/wp-json/slimstat/`
tracking routes, plain-permalink `?rest_route=/slimstat/...` requests and
`/wp-admin/admin-ajax.php` **at each applicable page/server/CDN cache**, before
WordPress starts. Read the rendered tracker parameters for the site's real URLs.
Do not cache tracking POSTs or rejected requests. Apply exclusions before purging
stale cached tracking responses.
The handler's no-store headers cannot undo a response already served by a cache.

Warm the frontend cache, submit a valid signed request, verify a tracking response
instead of HTML and exactly one new analytics row, then repeat with invalid input.
Record the cache product, version, rule and hit/miss headers. No untested CDN is
qualified by a plugin-level header test.

Also test two fresh visitors and direct bypass with AJAX and both REST variants
blocked. Count again after interactions and finalization settle: the first matching
row alone cannot rule out a later duplicate. These controlled checks do not promise
exactly-once delivery when a response is lost after a server write.

Server-only tracking cannot record pages served entirely from cached HTML. Cached
HTML and tracker assets can retain old URLs after an update; purge them as needed.
A cache-busting query value is ineffective when that cache ignores query strings.

## Reproducible local tools

Use `tests/docker/build-free.sh <commit>` and `tests/docker/build-pro.sh` to build
committed source. Record both `.ref` and `.sha256` files. `run-cell.sh` requires
`QUALIFICATION_FREE_ZIP`, `QUALIFICATION_FREE_SHA256`, `QUALIFICATION_PRO_ZIP` and
`QUALIFICATION_PRO_SHA256`; see `tests/docker/README.md` for the isolated stack.
Run the source tests on the frozen build tree with its production autoloader;
run PHPUnit on the development checkout with development dependencies.

For host-side Playwright against the Docker stack, set `WP_CLI_DOCKER_CONTAINER`
as well as `TEST_BASE_URL`, `WP_ROOT`, `MYSQL_SOCKET=''`, `MYSQL_HOST`, `MYSQL_PORT`,
`MYSQL_DATABASE`, `WP_ADMIN_USER` and `WP_ADMIN_PASS`. Otherwise chart fixtures try
to run host PHP against Docker's internal database hostname.

Use `tests/bench/lib/seed.php` with `seed-profile-verify.json` for synthetic history,
and `tests/docker/report-answers.php` for paired report answers. Save a database
snapshot before any destructive tests. Restore the identical fixture for each arm;
record unsupported/empty/error surfaces separately, never as matching zeroes.

## Bounded archive cleanup

Adding LIMIT to the parent delete alone is unsafe: copying a
different set, cascading unarchived children, mutable live rows and archive-key
collisions can destroy history. Parent batching must also bound event and heatmap
work. An advisory lock excludes other cleanup jobs but does not exclude concurrent
tracking writes. InnoDB row locks alone do not protect child insertion on a no-FK
installation; table locks introduce privilege requirements and block tracking.

Do not ship an unverified replacement of this path. Require real-database proof
for matching copy/delete sets, every interruption point, conflicting archive IDs,
many children per parent, independent event expiry, FK/no-FK, external storage,
concurrent tracking, convergence and a stopped continuation when empty.
`tests/Integration/purge-selection-mysql.php` checks a batch of 500 pageviews
and 500 events against 100,000 rows, with a retained-row fingerprint and a
20,000 handler-read ceiling. Retest the other cases when changing cleanup.

## Evidence boundaries

Keep insert-write time, HTTP endpoint latency, HTML TTFB, full-page load and
migration duration separate. Preserve #207's four budgets and #213's 50 RPS /
15 ms write P95 and 1M-row / 2 s admin P95. Local Docker timings are not host-led
approval. Record CPU, memory, runtime versions, cache state, settings, dataset,
errors, correctness, raw distributions, lock waits and the exact artifact hashes.

`measure.py` records one load run, Docker CPU/memory/I/O samples, database lock
counters and table/index sizes, raw k6 distributions, query counts and exact
tracked-row/resource cardinality. Install `tests/bench/mu/slimstat-bench-qlog.php`
on the disposable site and define `SLIMSTAT_BENCH=true` in its configuration.
Restore the vintage snapshot before each arm; install/activate that arm's ZIPs,
complete any normal migrations, and record their hashes separately. Use an idle
machine: do not run browser tests, builds or scans during qualifying timings.

```sh
SLIMSTAT_HOSTING_DISPOSABLE=1 WP_USER=admin WP_PASS=admin \
python3 tests/hosting/measure.py \
  --wp slimstat_hosting_perf_20261026-wp-1 \
  --db slimstat_hosting_perf_20261026-db-1 --database tests-v550 \
  --url http://127.0.0.1:18827 --run free550-tracking-1 \
  --mode tracking --output /tmp/hosting-evidence/free550-tracking-1
```

Repeat `tracking`, `concurrency`, and `admin` for each arm. For `admin`, supply
`--from-date 2026-08-01 --to-date 2026-08-31` to cover the historical fixture;
the current-day default would measure empty reports. Use a distinct run ID
and output directory each time. The `control` mode refuses to run while either
analytics plugin is active. Admin timings measure the authenticated HTML response,
not subsequent report AJAX, browser rendering or full-page load; use report-query
and browser evidence alongside them. Table row estimates are not correctness counts.

Run tracking again with `--sql-timing` to measure INSERT/INSERT IGNORE durations.
This explicitly enables WordPress SAVEQUERIES for that instrumented request;
its overhead means HTTP results from that run must not replace ordinary latency
results. The runner requires one insert sample and one unique stored resource per
iteration and checks the 15 ms insert P95 independently. Query values are omitted
from the duration ledger. Remove the MU plugin and arming constant after testing.
The local database credential in this fixture is disposable `root`; no production
target or database credential is accepted. Global lock counters include all work
on that database server, which must be isolated for attribution.

## October 2026 pilot checkpoint

The 26 October execution used `fix/hosting-approval-p0-p1` in both repositories.
The workspace evidence package at
`jaan-to/outputs/research/slimstat-hosting-unblock-2026-10-26/RESUME.md`
records current commits, exact artifact hashes, passed checks and retained failures.
`PERFORMANCE-RESULTS.md` records the required version comparisons and their limits.
These are qualification records, not provider approval or a production release.

`maintenance.php` and `report-contracts.php` require WP-CLI,
`SLIMSTAT_HOSTING_DISPOSABLE=1`, Docker hostname `db`, and a source database
named `wordpress` or `tests-*`. They clone only table definitions into their own
randomly named databases and drop those private fixtures in `finally`. They do
not purge the source database. These real-DB correctness checks passed against
the current installed artifacts; maintenance timings collected during other
work are not load benchmarks.

### Client identity and authentication

The `admin` mode authenticates once before measurement and imports that verified
session into each VU. Concurrent logins to a shared administrator account can race
WordPress session-token writes and invalidate an otherwise correct load test.

For distinct-visitor comparisons, install `client-fixture.php` as an MU plugin only
in the disposable Docker stack, define `SLIMSTAT_HOSTING_DISPOSABLE=true`, and run
with `BENCH_CLIENTS=distributed`. The fixture additionally requires `SLIMSTAT_BENCH`,
DB_HOST `db`, a `tests-*` database, a run label, and a valid198.18/16 address. Each
VU/iteration presents a distinct synthetic visitor (addresses recycle after250
iterations per VU). Apply this identical fixture to every version; it does not
disable the plugin's limiter. Without it, Free5.5's10hits/5seconds per-IP limiter
rejects most50RPS traffic from a single generator. Retain that single-IP result
as a separate saturation profile, not a valid accepted-hit throughput comparison.
Remove both MU fixtures and arming constants after qualification.

Admin VUs start on different reports, ensuring the first six VUs cover all six
screens even if slow requests prevent later iterations. Retain per-screen sample
counts when comparing versions. The initial synchronized workload reached only
four screens on the baselines and remains separately labelled stress evidence.

The original concurrency acceptance is zero503 responses; the200msHTTP P95 budget
applies to the50RPS tracking scenario. Concurrency still requires valid responses
and exact stored-row accounting. Tracking200ms, admin500ms, and instrumented
INSERT15ms budgets are unchanged. A previous harness incorrectly applied tracking's
latency threshold to the closed-loop concurrency scenario; retain those raw failures
and distinguish them from the original scenario requirements.
