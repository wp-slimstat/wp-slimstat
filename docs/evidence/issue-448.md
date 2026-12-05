# Issue 448: automated server traffic

Validated against development `5246a6ae`. Verdict: **VALID_BUG**, high confidence, medium severity. The reported requests are data, not instructions; no customer server or database was accessed. The reported sixfold increase cannot be independently quantified from the examples supplied.

## Root cause and previous fix

The 6.1.2 change assigned positive visit IDs to server pageviews. This corrected undercounting but made automated pageviews that looked like browsers count as human visits. The earlier #417 fix (`8b172ab9`, with subsequent session fixes) reused the same visit for cookieless server requests and expanded bot signatures. It did not prevent non-page requests from reaching the tracker or cover the signatures and headers in #448.

Three remaining defects are independently reproducible:

1. `wp-slimstat.php` registers `Tracker::slimtrack()` on `template_redirect` at priority 20. WordPress's template loader handles HEAD, robots and favicon responses after that action. The tracker therefore creates a pageview before WordPress exits without rendering a page.
2. `UADetector::BOT_GENERIC_REGEX` misses Chrome Privacy Preserving Prefetch Proxy and the Gort identifiers, both in the built-in detector and Browscap's shared safety net.
3. `Processor::process()` and `Ecommerce\Integration::trackedPage()` recognize only legacy `X-Moz` and `X-Purpose` headers. [Chrome documents `Sec-Purpose: Prefetch; anonymous-client-ip`](https://developer.chrome.com/blog/private-prefetch-proxy); modern requests pass both old checks.

## Implemented behavior

- The automatic server entry point returns before consent processing, session allocation or storage for HEAD requests and WordPress's robots/favicon template responses. Query conditionals are limited to `template_redirect`, avoiding query-before-initialization notices on login/admin hooks. Explicit `slimtrack_server()` calls preserve their programmatic contract.
- The shared bot pattern recognizes prefetch proxy and whole-word Gort identifiers. Existing Bots exclusion behavior is preserved: drop the request when enabled; otherwise retain it as `browser_type = 1`.
- One prefetch helper serves pageviews and commerce attribution. It accepts both modern headers, legacy headers, case differences and semicolon modifiers. Token boundaries prevent `not-prefetch` and `prefetching` from matching. Malformed non-string values do not throw.
- Prefetch exclusion still drops matching pageviews when enabled and retains the `[pre:yes]` note when disabled. This setting does not reclassify a browser's later ordinary navigation as a bot.

The change adds no queries, options, migrations, background tasks or dependencies. It does not modify existing stored pageviews, session identity rules, report definitions, or consent requirements. Static files served before WordPress are outside the tracker already. Normal GET/POST requests, admin/login tracking, client tracking and the explicit server API remain supported.

## Regression evidence

The new HTTP suite uses a disposable WordPress site and asserts database rows, positive human visit IDs and bot classifications. Requests use empty authentication state and explicit UAs. Each non-page test follows with an ordinary GET, preventing disabled tracking from producing a false pass.

Before production changes, 17 of 21 HTTP cases failed against development; the four working cases were the legacy prefetch controls. Afterward all 21 passed. Three added UA cases also failed first. The commerce tests independently failed on the two modern header variants with the original caller, then passed with the shared helper.

Fixtures required an Apache rewrite file and refreshing the product-CPT rewrite transient. The earlier invalid fixture runs are retained in the local evidence directory and are not counted as product regressions.

Unit coverage additionally checks malformed headers, false-positive token boundaries, normal desktop/mobile browsers, POST requests, calls outside the template hook, the explicit programmatic API, and both settings states for commerce attribution. The existing #417 cookieless/session tests and consent/API tests are included in regression validation.

## Scope and remaining scanner work

Issue #448 explicitly separates the two requested scanner mechanisms from its bug fix. They are **not implemented by this patch**. In the supplied examples, this patch addresses the ten prefetch-proxy visits and the Gort request. It does not claim to identify the two Chrome-impersonating scans (31 pageviews), distributed single-page crawling, or all causes of the reported sixfold increase.

An ordinary Chrome UA, no referrer, or a single 404 is insufficient evidence to label a visitor automated. Broadly blacklisting Chrome versions, IP addresses or all 404s would remove real visits. Existing resource/content exclusions drop individual requests but cannot retroactively classify their whole visit.

### Plan for configurable whole-visit classification

1. Add opt-in suspicious-path rules with the existing wildcard convention and an explicitly documented path-only matching contract. Normalize encoded paths once, preserve literal plus signs and spaces, and ignore query values. Supply narrow examples, rather than automatically flagging legitimate `/admin/`, `/vendor/` or content URLs.
2. Add opt-in response-status, count and time-window settings. Capture the actual final response status, not a client-provided status or a page-type guess. Bound values and keep the normal tracking path free of additional queries when both mechanisms are disabled. Exclude an isolated missing page and slow browsing from the default rule.
3. Persist the classification for the resolved visit, including cookies disabled/not returned, and update earlier pageviews of that visit. Keep bot identity separate from browser metadata: changing a shared browser-dimension row would classify unrelated Chrome users. Never accept unsigned visit IDs from requests.
4. Define the interaction with Bots exclusion and page exclusions before implementation. A first suspicious request that is dropped still needs bounded classification state, otherwise its next ordinary request becomes a new human visit. A signed follow-up or consent upgrade must not undo the classification.
5. Serialize or atomically aggregate error observations for simultaneous requests. A read-count-then-insert sequence can miss the threshold when all parallel requests read before any inserts. Prove the race with a synchronized HTTP test, and bound state growth under hostile traffic.
6. Reclassify the complete retained visit across main/archive storage and midnight boundaries, through the configured analytics connection. Avoid an unbounded update on every pageview: existing `dt, visit_id` indexes do not provide a visit-first lookup. Determine the required index migration and old-schema fallback before adding queries. Invalidate historical report and goal caches after successful changes; preserve diagnostics on partial failures.
7. Respect consent, site boundaries, daily identity rotation, privacy deletion, session expiry and both extend-session settings. HMAC-only temporary state must expire. Keep cookie-backed visits independent; document the existing IP/UA ambiguity for cookieless visitors behind shared connections.
8. Test the customer's two scan sequences, first-hit detection, retroactive and future classification, concurrent bursts, window boundaries, repeated/mixed statuses, ordinary 404s, successful legitimate paths, forged cookies, denied consent, multisite, external databases, archived rows, consent upgrades, browser-dimension normalization and cache invalidation. Exercise the settings UI, sanitization and translations, then run PCP and the full compatibility matrix.

No bulk historical repair is included: old rows do not contain enough evidence to prove every browser-like request was automated. A separate administrator-reviewed repair would need explicit selection criteria and a preview of the affected visits.
