# Additional consent packages — 19 December 2026

This supplements the [free-plugin matrix](README.md). It qualifies the configurations below, not every setting or a site's legal compliance. Original plugin folders and ZIPs were left unchanged. Tests use disposable databases, native banner controls and the shared Free/Pro consent boundary.

## Setup and package review

| Supplied package | Version | Integration and setup |
| --- | --- | --- |
| Complianz Premium | 7.6.7 | Native WP Consent API. Finish first-run installation, choose EU opt-in for all visitors, require consent for Statistics and enable the banner and manage-consent control. Geolocation and regional exceptions are outside this run. On a local URL with a port, enable cookies on the root path. |
| FAZ Cookie Manager | 1.34.3 | Native WP Consent API, default Analytics choice and revisit control. Keep its blocking enabled. The SlimStat change below fixes withdrawal with its immediate reload and REST blocking. |
| Pressidium Cookie Consent | 1.9.2 | Native WP Consent API. Keep Analytics optional; add a persistent `<button data-cc="c-settings">Cookie Settings</button>`. |
| Real Cookie Banner Pro | 5.4.1-25758 | Conditional: the same [single Statistics-service mapping](README.md#free-real-cookie-banner-mapping) as Free, with explicit opt-in and opt-out callbacks. Add the persistent settings shortcode. Paid templates, multiple independently selectable analytics services and their shared-category mapping are not qualified. |
| SureCookie | 1.7.0 | Native WP Consent API. Add `[surecookie_reconsent_button]` so visitors can change a saved choice. This supplied version is distinct from 1.9.0 in the earlier matrix. |
| Zest WordPress | 2.8.0 | Conditional: the optional bridge below and the matching 2.8.0 engine bundle. The supplied source tree has no `dist`; the lab used the official matching npm package, without changing the source folder. |
| Zest engine | 3.0.0 | JavaScript library, not a WordPress plugin. Built from the supplied source and loaded separately in the lab. Uses the same optional bridge; it was not substituted into the 2.8.0 WordPress package. |
| Borlabs Cookie | 3.4.6 | **Unverified banner:** its frontend requires activation. No licensed installation is available; activation was not bypassed. Source review and ZIP inventory are not a compatibility pass. |
| zip-sources | Six archives | Package inventory, not another CMP. All five vendor ZIP payloads match the supplied plugin folders. WP Consent API 2.1.0 runtime files match the lab copy; only its readme differs. |

Use WP Consent API 2.1.0 with these configurations. In SlimStat, enable **Require visitor consent**, select **WP Consent API**, keep the category **Statistics**, enable **Wait for consent before any analytics**, and leave SlimStat's own banner off. Keep a visible preferences control. These test choices are not a migration or an automatic preset.

These configurations use category-level Statistics consent. Per-service or per-cookie exceptions while Statistics remains allowed require a separately verified mapping; they are not qualified by this run. An overall category grant must not be used to override a narrower denial.

Client tracking is for cached pages. Server mode was tested without full-page caching; it cannot count requests that a cache serves before WordPress runs. Server tracking also cannot read a browser-only privacy signal before the page is served. Keep the existing site's saved choices when updating, then review and test them explicitly. Purge old HTML and tracker assets after deploying the update.

## Withdrawal fix

FAZ reproduced a shared-runtime bug: after withdrawal, its network interceptor returned an empty success response for `/wp-json/slimstat/v1/consent-change` and immediately reloaded the page. The next cached page blocked the tracker script, so its HttpOnly cookie could remain even though new analytics rows were blocked.

SlimStat now starts cleanup when it observes the transition to denied, including during pagehide. If REST cleanup fails, it calls the existing deletion-only AJAX action with `keepalive` where available. That request carries only `action=slimstat_consent_revoked`: no pageview, event, identifier or grant. A newer consent grant cancels an unstarted fallback. Confirmed cleanup clears the retry marker; failed cleanup retains the existing bounded retry behavior. An ordinary first visit without consent stays silent. There are no new settings, schema changes, per-request option writes or automatic feature enablements.

## Optional Zest bridge

Zest 2.8.0 and 3.0.0 do not publish WP Consent API statistics choices themselves. Releasing a blocked script is insufficient to grant SlimStat consent.

1. Install the complete, matching Zest package and WP Consent API. Use Zest as the site's single Analytics consent manager, with geolocation auto-allow disabled for the tested opt-in setup.
2. Copy [zest-wp-consent.php](adapters/zest-wp-consent.php) to `wp-content/mu-plugins/zest-wp-consent.php`. This example is **not loaded or installed by SlimStat**, and the release ZIP does not contain test files. Remove it when replacing Zest with another CMP.
3. The bridge recognizes the WordPress script handle `zest-cmp`. A separately integrated engine must use the `zest-engine` handle and set `window.ZestConfig` before that bundle. Other handles require adapting this example before use.
4. The bridge adds only WP Consent API's Statistics choice cookies to Zest's necessary keys. This permits saving **denial** while optional cookies are blocked. The SlimStat tracking cookie is never made necessary. Declare the optional SlimStat analytics cookie in the site's cookie information.
5. Keep Zest's preferences widget visible and use the SlimStat settings above. Test no choice, Analytics-only acceptance, rejection, returning visitors and withdrawal.

The bridge uses Zest's saved Analytics choice on both PHP and JavaScript paths. Missing, malformed, non-boolean, unknown-version, future-dated or older-than-one-year choices deny access; an old WP Consent API grant cannot override Zest's denial on the server. It maps only Statistics and anonymous Statistics; it does not grant marketing or functional consent. The browser's cookie expiry remains authoritative for the configured shorter lifetime. No legal basis is inferred from regional defaults.

## Evidence and limits

The local lab uses WordPress 7.2, PHP 8.2.36, MySQL 8, WP Consent API 2.1.0 and WP Super Cache 3.1.7. Pro is 3.1.3 at `a4c984a9`, activated through SlimStat's own CI fixture. No third-party activation was faked. Headless-browser bot indicators were disabled only in the test harness because Pressidium intentionally hides its banner from bots; visitor choices were made through real buttons.

The six observed stages are no choice, accept, returning accepted, withdraw, returning denied and fresh rejection. Passing flows record `[0,1,2,2,2,2]` pageviews and tracking-cookie presence `[false,true,true,false,false,false]`. Accepted rows remain retained. Cached client tests verify identical server-render tokens on repeat HTML. Pro tests flush a real interaction through pagehide, verify heatmap rows after acceptance and no new heatmap rows after withdrawal. Browser-assisted Server tests still run banner JavaScript; they are not JavaScript-disabled banner tests.

**All 28 transport lifecycles passed**: seven available configurations across client REST, AJAX, cached ad-blocker bypass and uncached Server mode. Bypass and Server were paired with Pro. Both Zest versions also passed Analytics-only acceptance with Marketing and Functional off. Two Pressidium runs confirmed that GPC and DNT still block all SlimStat rows, cookies and Pro heatmaps after a native Accept All. These two signal tests used test-only browser/header emulation. [Per-case evidence and package hashes](added-results.json) record the 32 passing flows. Native cookie cleanup failures and incorrect initial lab configurations are retained in local evidence rather than counted as passes. Pressidium emits a third-party PHP 8.2 deprecation during activation; it is not a SlimStat warning and its source was not modified.

These runs do not qualify Borlabs activation, Cookie Rocks Pro, paid service templates, regional/geolocation rules, every browser/CDN, or multiple CMPs running simultaneously. Cookie Rocks Audit remains distinct from the banner in issue #465. No merge or release is performed by this qualification.

The full source-level gate, consent/fallback regressions, optional-bridge tests and heatmap tests pass. The committed runtime `6b10b04c` passes the hosting guard against remote stable tag `v6.1.4` (`28436a8e`), on WordPress 7.1.4 / PHP 8.2.29: both anonymous HTML requests have zero writes and no cache/cookie headers, both eight-request tracking phases produce eight distinct inserts, and the 10,000-row report stays within its read/write budgets. Jetpack 16.4 activation/upgrade uses synthetic local registration. Connected staging qualification remains unverified.

The installed Free/Pro package bytes match their ZIPs; the packaged pair passes the cached FAZ withdrawal lifecycle. Plugin Check 2.2.0 with experimental and all severity levels reports Free: zero errors and one established-slug warning; Pro: one commercial-updater distribution error and three updater/slug warnings. These retain their [reviewed dispositions](../../../docs/privacy-audit-2026-11-13/plugin-check-review.md); no findings or checks were suppressed. Earlier toolbar-scope dispositions remain applicable even though this scan context did not emit them. This is not a zero-finding scan.
