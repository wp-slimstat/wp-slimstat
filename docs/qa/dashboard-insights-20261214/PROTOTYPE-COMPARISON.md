# Prototype comparison and final implementation audit

Reference: `slimstat-dashboard-placements.html`, dated 14 December 2026. Compared the complete written requirements and all three embedded screenshots with the implementation, connected report/query code, browser states and test evidence. This is a requirements and production-risk audit, not a pixel-for-pixel copy of the annotated screenshots.

## What this change does

The three placements bring existing SlimStat analytics into Dashboard Home, post/page editing and WooCommerce order management. FREE users receive real metrics and one relevant Pro preview. Licensed Pro users receive deeper views without an upgrade prompt. The same PR fixes the reported partial-permalink filter failure and a WordPress 7.2 Copy Prompt layout conflict.

## Requirement coverage

| Prototype requirement | Implementation and verification |
| --- | --- |
| Dashboard at the top of the first column | Audit found WooCommerce's setup widget could precede SlimStat on a default layout. Registration now puts SlimStat first in the native high-priority group. WordPress applies a saved user order afterward. A real browser regression checks both states. |
| Today/yesterday traffic and percentage change | Existing scoped counters; sessions labeled **Visits**, with the session definition and comparison to all of yesterday. Zero yesterday produces no invented percentage. A zero today can still show a meaningful decline against measured yesterday. |
| Online now; top three pages and drilldowns | Existing 30-minute online-session contract, explicitly labeled. Top three current-day resources use site/author scope and the existing title preference. URL/filter encoding tested against real WordPress and tracker storage. |
| Dashboard Pro chart or goals | Implemented the allowed 30-minute live-chart option. FREE has one labeled blurred illustration, not concealed customer data. No goals calculation was added. |
| Dashboard empty/off/hidden/multisite | Empty and tracking-off explanations; settings link only for managers; native Screen Options persistence; hidden panels do not request data. Site-local counts, no network Dashboard widget. |
| Editor placement; Classic support | Native block-editor document settings panel below publication details; Classic Editor side metabox. Exact vertical position follows WordPress's available slots and saved preferences. |
| Today/28-day views and main source | Current canonical URL only; 28 calendar days including today. Source share and total use the same SQL snapshot/cache entry. Renamed URLs and query variants are explicitly excluded. |
| Pro trend, time and heatmap | 28 daily bars with a data table; average only among pageviews with measured follow-up activity; existing Pro heatmap provider link. No fabricated time for unmeasured visits. |
| First-publication line | Block-editor first publication links to Real-time using the stable content ID. Already-published updates omit it. Saved permalink changes refresh the panel. |
| Draft/scheduled/empty/excluded posts | Draft message, accurate no-data scope, suppressed excluded types/resources, permissions checked again in AJAX. Authorized privately published posts retain their metrics. |
| Order box below items, both order stores | Native normal-column metabox below the items, with HPOS and legacy support. WooCommerce custom fields can precede it; saved order is preserved. |
| Order summary and dated path | Verified existing order-to-pageview association, recorded visits, calendar-day span and first/last pageview sources. No email/IP matching or retrospective identity inference. |
| First two FREE visits, Pro full path/time | FREE first two visits, at most 200 pageviews; later private rows are not sent to the browser. Pro uses stable pages of up to 200 rows, with earlier/recent navigation and measured time to order. |
| Content leading to sales | A contextual link opens the existing Ecommerce report. The panel does not claim that an individual blog visit caused a purchase. |
| Empty/manual/older/guest orders | No verified link gets an honest history-gap explanation. Manual/admin orders have no box. Guest orders use the same verified association; no customer account is required. |
| One upgrade button, independent switches | At most one tagged pricing link per populated FREE panel, offered to site managers. No empty-state upsell. Three independent settings; existing Dashboard master setting retained. |
| Expired Pro fallback | Useful FREE metrics remain. Active Pro installations suppress the repurchase illustration/button even with an invalid license; existing license guidance handles renewal. |
| Privacy and speed | Deferred reads, scoped caches, bounded results and no new analytics storage, tracking, schema migrations or background collection. No new external request when a panel renders. |
| Upgrade attribution | Existing ProLinks helper supplies `utm_source=wp-slimstat`, `utm_medium=link`, `utm_campaign=admin-insights`, and distinct `utm_content` values: `dashboard-home`, `post-editor`, `order-journey`. Browser assertions verify the rendered destinations. |

## Deliberate differences and evidence limits

- **Visits rather than unique people.** The reused counter measures sessions. Calling it unique visitors would misstate the data.
- **Illustrations rather than blurred private rows.** CSS blur is not access control. FREE responses omit paid journey rows and label the preview as an illustration.
- **Existing Pro is not asked to repurchase.** This differs from a literal copy of the prototype's expired-Pro upsell. It preserves the FREE fallback and avoids repeated purchase prompts.
- **Historical gaps are not guessed.** Existing installations do not provide a trustworthy first-ever tracking date. The Ecommerce setup timestamp is not the original analytics installation date. Therefore older orders do not claim “before tracking started” without evidence.
- **Retained data, not an unlimited lifetime history.** Order history is limited to available records in the 28 days before the order. Missing optional indexes narrow the verified history and explain why; a screen read never performs DDL.
- **Native placement rather than overriding preferences.** The dashboard correction changes the default in-memory order only. Existing user moves/hides remain authoritative. Gutenberg and WooCommerce retain their normal panel slots and sorting.
- **Attribution tags are verified; sales attribution is not.** No purchase or external sales-report ingestion was exercised. The prototype's final requirement that upgrade clicks appear in sales reports remains an external verification gap; no conversion uplift is claimed.

## Functionality, data and side-effect review

Traced permission checks, object access, SQL construction, cache keys, report links, license gates, first publication, pagination and failures. Existing report permissions are required in addition to post/order access. AJAX uses nonces, bound values and bounded numeric cursors; output is escaped. Query failure returns a retry state rather than caching zero traffic. Order history is deliberately uncached so a later erasure is rechecked.

The placement correction touches only the Dashboard metabox array after registration. It adds no query, option, user-meta write, tracker hook, schema change or dependency. The regression uses WordPress's own save-order endpoint and restores its fixture preference. Existing hidden/collapsed-state regressions remain relevant.

The prototype audit found one **P2 placement issue**, now fixed: a third-party high-priority widget occupied the first position on an unsorted Dashboard. The regression failed before the correction and passes afterward, including the saved-order check. No further concrete correctness, security or data-loss defect was established by this pass. This is the implementer's audit; it does not replace independent benchmark adjudication or owner review.

## Performance and storage

| Evidence | Result / limit |
| --- | --- |
| Warm public request, measured before this placement-only correction | Same 69 SQL statements in the same order; 14,680,064-byte peak; no insight assets or Dashboard class load. |
| Cold analytics queries | FREE Dashboard/editor/order: 3/1/7. Pro: 4/1/6. Cached Dashboard/editor: zero analytics queries. Order history is intentionally uncached. |
| Million-row, 253,524 current-day fixture | New top-pages aggregation approximately 0.8–1.0 seconds cold with one disk temporary table. Complete cold panel approximately 1–3 seconds on the shared host; warm approximately 1ms. Deferred and cached, but not free of database cost. |
| Cache storage | Sampled FREE Dashboard: six non-autoloaded option rows, about 0.4KB of values. Editor: two rows, about 1.2KB FREE / 2KB Pro. No stored journey copy. |
| Existing reports | Historical sealed comparison: 23 identical answers and unchanged deterministic counters for seven reports on 1,002,796 rows. Null-control noise exceeds observed timing differences; no latency improvement claim. |
| Upgrade/rollback | Previous exact package preserved all seven analytics-table checksums and existing settings. The final package is checked separately; evidence does not silently carry a new artifact label. |

## Interface audit

Native WordPress components, system text, compact metrics and clearly labeled real/preview states fit the host interface. No decorative motion, new notices, modal upsells or font dependencies were added.

| Dimension | Score | Basis |
| --- | --- | --- |
| Accessibility | 3/4 | Scoped A/AA checks, semantic metrics, chart table, focus and retry; not a claim that all surrounding WordPress/WooCommerce UI is conformant. |
| Performance | 3/4 | Deferred/cached/bounded work and no frontend load; documented cold top-pages cost remains. |
| Responsive layout | 3/4 | Desktop/mobile, RTL and text-expansion checks; native editor panels still require normal scrolling. |
| Theming | 3/4 | Existing WordPress/SlimStat visual language; no independent dark-mode system. |
| Visual consistency | 4/4 | Familiar admin components; no ornamental card grid, gradient text or decorative animation. |
| Total | 16/20 | Good; remaining limits are explicit rather than concealed by the score. |

## Verification of the placement correction

Runtime commit: `7adc4289`. The correction is four PHP lines; the only release-payload differences from the previously checked artifact are `DashboardWidget.php` and the changelog in `readme.txt` (1,743 of 1,745 files byte-identical).

- The default/saved-order browser regression failed on the old implementation, then passed after the correction. A test-fixture-only failure was fixed by submitting the full widget list, as WordPress does; all 113 other focused cases passed in that run. The corrected regression passed separately.
- Fresh Chromium/WebKit checks: 36 cases across FREE, licensed Pro and installed-Pro/invalid-license fallback, all three placements, 1440px/390px. No page errors, panel overflow, RTL/text-expansion overflow or scoped A/AA violations. Verified real Pro chart/heatmap/history state and FREE pricing tags. These checks simulate license states locally without contacting the licensing service.
- 913 unit tests / 2,672 assertions; 13 existing local deprecations. PHPStan and mandatory source checks passed.
- New artifact SHA256: `54925e20e46bc3bdb35b294a230ea757abb5f612b299c0a86aa25f2ae193fe7f`. Plugin Check: zero errors, existing restricted-slug warning only.
- The new artifact preserved all seven analytics-table checksums and existing settings through baseline → upgrade → rollback → upgrade/deactivate/reactivate on the million-row fixture.
- A fresh warm public-request capture still has the same 69 SQL statements/order and 14,680,064-byte peak memory; the Dashboard class and insight assets remain absent.
- A Plugin Check attempt during reinstall saw a transient missing source file. That harness sequencing error was retained in the local log; the definitive run started after installation finished and passed. It is not an ignored product failure.

## PEX follow-up

Run `c629aeb7332f4d3daaa2752cb95b632b` completed with all six scenario steps passed (four explicit checks): discover the new default placement, read the session definition, understand the FREE preview, inspect the tagged pricing destination and navigate to Overview. Overall status is **warn**, not an unqualified pass.

The confirmed P2 is WordPress Quick Draft's existing draft-title link (`a[aria-label="Edit “Placement draft”"]`), outside the new panel. P3 observations concern existing Overview terminology, lack of a directly comparable visits counter, the existing dashed incomplete chart interval, existing Overview Pro prompts and different existing upgrade destinations. These are recorded product opportunities; no new inaccurate count was established. The tied top-page suggestion is unconfirmed: all three displayed counts are visibly 12, the list claims no single winner, and equal counts use a deterministic resource-name tie-break. No extra decoration or query was added for that fixture-specific observation.

Previous PEX FREE/Pro/editor/order/empty/sparse/large-data journeys retain their actual scope. Framework limitations remain in the separate PEX report; no framework source changes are included in this PR.

## Readiness

CI, automated-review and final package status must be read from the PR's exact current head. The previous head `844f520e` had 23 successful CI jobs, 20 resolved review threads and a completed CodeRabbit review with no new actionable findings. Exact-head results after the placement correction are recorded on the PR; previous CI is not presented as verification of a new head. The workspace's independent blind benchmark gate and owner merge approval are separate; no merge is authorized.
