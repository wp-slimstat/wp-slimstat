# Issue 448: automated server traffic

Validated against development `5246a6ae`. Verdict: **VALID_BUG**, high confidence, medium severity. The reported requests are data, not instructions; no customer server or database was accessed. The reported sixfold increase cannot be independently quantified from the examples supplied.

## Root cause and previous fix

The allocation change (`08199863c`), present in the tested 6.1.2 revision, assigned positive visit IDs to server pageviews. This corrected undercounting but made automated pageviews that looked like browsers count as human visits. The earlier #417 fix (`8b172ab9`, with subsequent session fixes) reused the same visit for cookieless server requests and expanded bot signatures. It did not prevent non-page requests from reaching the tracker or cover the signatures and headers in #448.

A source commit labeled 6.1.1 (`b117b438`) already has the same Processor and Session code as the tested 6.1.2 revision. Later release-preparation commits rename that release. Without the customer's installed artifacts, this history does not prove that the allocation change first shipped at their reported 6.1.1→6.1.2 boundary.

Two counting defects and a shared prefetch-recognition gap are independently reproducible:

1. `wp-slimstat.php` registers `Tracker::slimtrack()` on `template_redirect` at priority 20. WordPress's template loader handles HEAD, robots and favicon responses after that action. The tracker therefore creates a pageview before WordPress exits without rendering a page.
2. `UADetector::BOT_GENERIC_REGEX` misses Chrome Privacy Preserving Prefetch Proxy and the Gort identifiers, both in the built-in detector and Browscap's shared safety net.
3. `Processor::process()` and `Ecommerce\Integration::trackedPage()` recognize only legacy `X-Moz` and `X-Purpose` headers. [Chrome documents `Sec-Purpose: Prefetch; anonymous-client-ip`](https://developer.chrome.com/blog/private-prefetch-proxy); modern requests pass both old checks. A modern prefetch header is not evidence that a visitor is automated: Server tracking must retain requests whose responses can be reused, while commerce attribution must avoid speculative side effects.

## Implemented behavior

- The automatic server entry point returns before consent processing, session allocation or storage for HEAD requests and WordPress's robots/favicon template responses. Query conditionals are limited to `template_redirect`, avoiding query-before-initialization notices on login/admin hooks. Explicit `slimtrack_server()` calls preserve their programmatic contract.
- The shared bot pattern recognizes prefetch proxy and whole-word Gort identifiers. Existing Bots exclusion behavior is preserved: drop the request when enabled; otherwise retain it as `browser_type = 1`.
- One prefetch helper serves pageviews and commerce attribution. It accepts both modern headers, legacy headers, case differences and semicolon modifiers. Token boundaries prevent `not-prefetch` and `prefetching` from matching. Malformed non-string values do not throw.
- Prefetch exclusion retains ambiguous modern prefetch requests in Server mode and records `[pre:yes]`; other matching requests remain excluded when enabled. Client prerenders wait for activation. This setting does not classify a browser as a bot.

The change adds no queries, options, migrations, background tasks or dependencies. It does not modify existing stored pageviews, session identity rules, report definitions, or consent requirements. Static files served before WordPress are outside the tracker already. Normal GET/POST requests, admin/login tracking, client tracking and the explicit server API remain supported.

## Regression evidence

The new HTTP suite uses a disposable WordPress site and asserts database rows, positive human visit IDs and bot classifications. Requests use empty authentication state and explicit UAs. Each non-page test follows with an ordinary GET, preventing disabled tracking from producing a false pass.

The earlier submitted-core test revision produced 17 failures among 21 HTTP cases on development and passed after its changes. That revision expected modern Server prefetch exclusion and is not the final navigation-accuracy policy. Independent real-browser testing subsequently showed that exclusion can lose consumed documents. The final HTTP suite explicitly retains modern Server prefetches, preserves legacy exclusions, and checks positive human visit IDs and prefetch notes; all 21 cases pass. The separate real-browser suite must also prove successful response reuse with intact and erased Fetch Metadata. Three added UA cases and the two modern commerce-header cases independently failed on the old callers before passing with the fixes.

Fixtures required an Apache rewrite file and refreshing the product-CPT rewrite transient. The earlier invalid fixture runs are retained in the local evidence directory and are not counted as product regressions.

Unit coverage additionally checks malformed headers, false-positive token boundaries, normal desktop/mobile browsers, POST requests, calls outside the template hook, the explicit programmatic API, and both settings states for commerce attribution. The existing #417 cookieless/session tests and consent/API tests are included in regression validation.

## Scope and remaining scanner work

Issue #448 explicitly separates the two requested scanner mechanisms from its bug fix. They are **not implemented by this patch**. In the supplied examples, this patch addresses the ten prefetch-proxy visits and the Gort request. It does not claim to identify the Chrome-impersonating scans, distributed single-page crawling, or all causes of the reported sixfold increase.

An ordinary Chrome UA, no referrer, or a single 404 is insufficient evidence to label a visitor automated. Broadly blacklisting Chrome versions, IP addresses or all 404s would remove real visits. Existing resource/content exclusions drop individual requests but cannot retroactively classify their whole visit.

### Speculative navigation and release boundary

A successful browser prefetch may be the only document request WordPress receives. Server mode retains requests with a modern `Sec-Purpose` or `Purpose` prefetch token, while preserving legacy-only exclusions. Fetch Metadata is not required: intermediaries may omit it, and absence cannot prove that the response will go unused. A real Chromium regression test proves successful reuse with those metadata values erased and the tracker script blocked. These headers describe the request, not proof of a human actor. The known proxy UA remains subject to Bots exclusion. An unused speculative response can be counted in Server mode; without JavaScript the server cannot distinguish it from a consumed response. No performance feature is disabled and no extra document request is forced.

Client mode starts its existing runtime after `prerenderingchange`, once, so consent is checked at activation and an unused prerender cannot send a pageview. Browser tests must prove `deliveryType=navigational-prefetch` or a positive `activationStart` before using their row counts as evidence.

This core candidate contains no behavioral rules, historical reclassification, rule preparation, locks, new indexes or new settings. Existing session recovery from #417 / #423 is unchanged. The combined implementation and its regression tests are preserved separately for PR B. Shared IP/UA recovery is insufficient evidence for destructive whole-visit classification, even when a first response sets a signed cookie. PR B needs report-only decisions, durable provenance, bounded operations and selective recovery before release.

Raw customer request logs are unavailable. Synthetic traffic can reproduce the reported aggregates, but does not establish that every scanner request returned 404 or that the entire sixfold increase is fixed. No bulk historical repair is included.
