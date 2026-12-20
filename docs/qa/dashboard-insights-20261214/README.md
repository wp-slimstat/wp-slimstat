# Dashboard insights and permalink fix: verification evidence

The [prototype comparison and final audit](PROTOTYPE-COMPARISON.md) maps every placement requirement, records the default-order correction, and explains intentional differences and remaining external verification gaps. Screenshots were refreshed after that correction.

All implementation changes are on `feat/dashboard-insights-and-fixes`, based on
`cbc49a46`. The initial implementation tree is `be198e00`; a follow-up corrects the two
tracking-disabled checks to use SlimStat’s existing `is_tracking` setting. This directory is excluded from release ZIPs by the existing
`/docs` distribution rule. Screenshots use synthetic records.

## Changes and safety boundaries

- Dashboard Home: optional native widget, today/yesterday metrics, online activity,
  top three pages, literal report links, and a licensed Pro live chart.
- Post/page editors: current-URL pageviews, recorded sources, explicit 28-day scope,
  draft/empty states, and licensed Pro trends and measured time on page.
- WooCommerce orders: existing verified checkout associations, clear retained-data
  gaps, first two visits in FREE, and bounded history pagination in licensed Pro.
  Supports HPOS and legacy orders. No matching by email or IP.
- One labeled Pro illustration per populated FREE panel. Active Pro installations
  do not receive a repurchase prompt. Empty/draft states have no upsell.
- The partial-permalink failure in
  [issue #459's retest](https://github.com/wp-slimstat/wp-slimstat/issues/459#issuecomment-7690982414)
  is covered: `hello+world` also matches stored `hello%20world`, while literal plus
  matches remain valid. Negative filters exclude both forms; regex is unchanged.
  This does not claim the issue's separate Unicode-picker work.

No tracking changes, schema migrations, new analytics tables, index additions, or
historical rewrites. Existing settings and Dashboard/title preferences remain in
effect. AJAX handlers check nonce, report permission and object access. Values and
cursors are bound; output is escaped. Order history is not cached, so erasure is
rechecked on each request. Missing optional indexes select a narrower verified
history instead of triggering DDL or an unrestricted scan.

## Local validation

| Check | Verified result |
| --- | --- |
| Unit | 913 tests / 2,672 assertions; 13 existing deprecations |
| Integration | 208 tests / 872 assertions; one existing deprecation |
| Focused browser suite | 97 placement/permalink tests and 16 AI-message regressions passed after the review fixes; replaced mock URL tests now use real WordPress and tracker storage |
| FREE-only | 30 placement tests passed with Pro absent |
| Broader regression | 48 tracking, licensing, Dashboard, accuracy and upgrade tests passed |
| Static analysis | PHPStan passed with PHP 7.4 target; mandatory source gates passed; 85 relevant mutations killed, zero survivors/invalid |
| Plugin Check | Final packaged artifact: no errors; existing restricted `wp` slug warning |
| Browsers | 36 panel checks: Chromium, WebKit and Firefox; FREE/Pro; 1440px/390px |
| Layout/i18n | RTL and doubled text fit; translated/escaped strings; generated catalog checked; zero scoped WCAG A/AA violations |
| Compatibility floor | PHP 7.4 / WP 5.6: packaged FREE + licensed Pro 3.1.3 activation, tracking, admin, 25 scans passed |
| Older Pro | PHP 8.3 / WP 7.2 + Pro 3.1.2: activation, licensed provider, tracking, 25 scans passed |
| Core upgrade | Actual WordPress 7.1.5 → 7.2 database/core update and placement checks passed |
| Multisite | Network activation and new child; distinct per-site counts; no network Dashboard widget |
| External database | All three populated panels passed with analytics in a separate database |
| Update/rollback | Million-row baseline → candidate → baseline → candidate: seven analytics checksums and every existing setting preserved |
| Concurrent requests | Five users / 30 seconds / 130 requests; no HTTP or content-check failures |

The initial floor harness needed a guarded local entitlement before asserting that
paid providers were registered. This changes test setup, not product licensing.
The macOS Firefox process could not start under its OS sandbox. The standard
Playwright Linux image subsequently passed all 12 Firefox checks without changing
host sandbox settings. The local fixture was restored to FREE afterward.

An immediate WebKit mobile axe scan initially logged core stylesheet-fetch
warnings. Normal navigation and the repeat scan after editor styles settled had
no page errors. The final 24 Chromium/WebKit checks also recorded no page errors;
the original observations remain in the local logs. No plugin change was needed.

Full logs and scripts are retained in the workspace QA directory
`jaan-to/outputs/dev/dashboard-placements-20261214/`. The JSON files alongside this
report provide portable browser, load, frontend-query and rollback evidence.
Fixture credentials and settings secrets are omitted.

The first GitHub WP 7.2 lane exposed a SHORTINIT test-bootstrap dependency on
`WP_HTML_Processor` and `WP_HTML_Text_Replacement`. The harness now loads both
with the existing older-core guards and accepts core’s valid `&#38;` separator
alongside `&#038;` and `&amp;`. All 109 real-WordPress escaping assertions pass;
raw separators and double escaping remain rejected. Product escaping was unchanged.

## Performance and storage

| Measurement | Baseline / before | Candidate / after |
| --- | --- | --- |
| Existing reports, 1,002,796 rows | 23 report answers | Byte-identical answers; identical deterministic counters for seven measured reports |
| Warm frontend SQL | 69 statements | Same 69 statements, in the same order |
| Warm frontend peak memory | 14,680,064 bytes | 14,680,064 bytes; no insight assets |
| New FREE panels, cold analytics queries | No placement | Dashboard 3; editor 1; order 7 |
| New licensed Pro panels, cold analytics queries | No placement | Dashboard 4; editor 1; order 6 |
| Cached Dashboard/editor analytics queries | No placement | 0; order history deliberately remains uncached |

At 253,524 current-day pageviews and one million rows overall, the new top-pages
aggregation took approximately **0.8–1.0 seconds cold**, including one disk temporary
table. The complete cold Dashboard renderer took approximately 1–3 seconds on the
shared local host; cached rendering was approximately 1ms. Editor/order reads were
usually single-digit milliseconds. These are measured limits, not production SLAs.
Deferred loading avoids adding these reads to the blocking Dashboard request.

The sampled FREE Dashboard cache used six non-autoloaded option rows, approximately
0.4KB of values; the editor now uses two, approximately 1.2KB. Existing expiring
transients are reused. No journey history is stored in options. Pro charts increase
cache payloads (about 2KB for the sampled editor). Responses are bounded to 200 order pageviews plus a one-row sentinel.

The null control compared identical code against 1,002,599 rows. Its timing
variation exceeded the observed change for all seven reports. Therefore no existing
report speedup or latency regression percentage is claimed. Independent blind
adjudication of the sealed benchmark packet is recorded separately when complete.

The review follow-up remeasured both tiers on the same million-row fixture. The
Pro Dashboard avoids the unused referrals scan: five analytics statements become
four, removing 1,000,001 sequential row reads in this fixture. Editor totals and
source share now use one statement and one cache entry to share a DB snapshot.
Both indexed resource scans still examine the same 476 fixture rows in total.
The existing UNION builder adds one bounded temporary result (at most 29 rows),
27 key reads and 30 sequential temporary-row reads; no extra disk temporary table
was observed. This is an explicit small cost for consistent percentages, not a
claimed latency improvement. Order query counts and deterministic counters are
unchanged. All four captures preserved analytics counts/ID/time sums. The initial
measurement refused a stale Ecommerce database-readiness marker left by the
external-database rehearsal; it was corrected only on the guarded disposable
fixture before both arms were captured.

## Product experience and review

PEX exercised fresh/empty, sparse, FREE and licensed Pro desktop/mobile journeys,
upgrade discovery, and the million-row Dashboard. Final scenario oracles passed.
Fixes prompted by those runs include period/source labels, absent-baseline copy,
singular labels, the Overview link label, saved-permalink refresh, and no repurchase
prompt for active Pro installations. PEX's overall warnings include existing
WordPress/WooCommerce findings and framework execution problems; they are not
relabeled as product passes. The corrected real tracking-off setting was also
verified by PEX in Dashboard (`ff471e82d85a4a7c9cc6bd42583fa0bc`) and editor
(`c0c5ffc27020401693dc1e3897f389b6`), three checks each with no gaps. See [PEX-IMPROVEMENTS.md](PEX-IMPROVEMENTS.md).

The once-per-branch simplification pass used Ponytail's review criteria because the
named `/simplify` command is unavailable in this environment. Callers of shared
counter/chart methods, access boundaries, cached error handling, SQL bounds,
pagination, editor lifecycle and distribution exclusions were reviewed. A final side-effect trace found that both disabled-state checks used an unused
`tracking` key. Both were corrected to the existing `is_tracking` preference.
The Dashboard regression and a new editor regression failed before the fix; all
18 affected browser cases passed afterward. No tracking behavior was changed. This is an implementer review, not independent
benchmark adjudication or a claimed invocation of the unavailable command.

A final edge-case regression verifies that authorized editors can read existing
analytics for privately published posts; private publication is no longer treated
as an unpublished draft. The test failed before the two status checks were
corrected. Object permissions and tracking remain unchanged.

Review regressions cover multi-parameter drilldowns, canonical tracker storage,
zero-today comparisons, one-minute refresh after a slow response, scrolling back
without IntersectionObserver, unused referral
query failures, concurrent pageview arrival, and order-history deletion races in
HPOS and legacy storage. Simplified mock URL tests were replaced by tests against
real WordPress serialization and actual tracker storage. Fixture cleanup restores
license options and saved permalinks, and removes the inserted rows. Dashboard
rows have a unique fixture fingerprint so cleanup also works when the zero-today
regression runs alone; all analytics fixtures require a disposable database.

The WordPress 7.2 CI lane exposed an existing Copy Prompt message layout conflict:
core button styles loaded after SlimStat's styles and overrode label alignment
and text wrapping. One scoped selector now preserves both. The three failing
mobile/long-translation cases were reproduced locally before the fix; the
existing assertions remain unchanged.

The public load summary initially included a disposable localhost session from
the test setup. That field was removed without changing measurements, and all
sessions for the synthetic administrator on both test sites were revoked. No
production credentials or customer records were used.

The post-review FREE PEX reruns established all scenario checks: Dashboard 4/4
(`c00283beca0142d4b8d2c346d707dcb1`), editor 3/3
(`b767bdee2b5e4ea5a5b5e2396ae77011`), and order 3/3
(`ef982ba970a04a75b94b02e4a3785324`), with no scenario gaps. Overall results remain
warnings: existing Overview reports use different time windows; existing
WooCommerce forms have accessibility findings; sidebar/low-page placement and
preview dismissal are optional product opportunities. The new Dashboard explicitly
labels its 30-minute online window and whole-yesterday comparison. Order sources
explicitly come from SlimStat pageviews, and the FREE list explicitly shows only
the first two visits. These observations do not establish new data inaccuracies.

GitHub CI, automated review and the final merge recommendation belong to the PR's
current head. This local evidence alone does not assert that those gates passed.
No merge is authorized.

## Screenshots

| Placement | FREE | Licensed Pro |
| --- | --- | --- |
| Dashboard | [Desktop](screenshots/dashboard-free-1440.png), [mobile](screenshots/dashboard-free-390.png) | [Desktop](screenshots/dashboard-pro-1440.png), [mobile](screenshots/dashboard-pro-390.png) |
| Editor | [Desktop](screenshots/editor-free-1440.png), [mobile](screenshots/editor-free-390.png) | [Desktop](screenshots/editor-pro-1440.png), [mobile](screenshots/editor-pro-390.png) |
| Order | [Desktop](screenshots/order-free-1440.png), [mobile](screenshots/order-free-390.png) | [Desktop](screenshots/order-pro-1440.png), [mobile](screenshots/order-pro-390.png) |


### Order-history privacy correction — 17 December 2026

The release candidate now limits order insights to the verified checkout visit (or its linked pageview if the visit index is unavailable). A matching browser fingerprint no longer links other visits to an order. This supersedes the earlier cross-visit totals, source attribution and first-two-visits behavior recorded above. Free shows up to the first 200 pageviews of that visit; licensed Pro retains pagination within the same visit. Native regressions reproduce disclosure of a separate same-browser visit and a prior-day anonymous visit before the fix, and exclude both after it while retaining checkout-visit pages. Stored analytics and the existing erasure/reassociation checks remain unchanged.
