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

The requested scope also includes both configurable scanner rules. Settings > Exclusions now has an optional suspicious-path list and a repeated-error rule with configurable HTTP statuses (400–599), response count (2–1000), and rolling window (1–3600 seconds). Defaults leave both rules disabled. Paths use the existing wildcard convention, ignore query strings and case, and decode URL bytes once. Literal plus signs remain literal. Lists are bounded to 100 paths of 512 bytes each.

Rules observe successful automatic server tracking calls at shutdown, after templates have set the actual response status. They do not trust a status, visit ID or pageview ID supplied by the browser. Consent, user/IP/resource/content exclusions, non-page guards, prefetch exclusions and known-bot exclusions run first. Explicit tracking API calls and AJAX follow-ups are not counted as additional HTTP error observations.

Once a rule fires, all retained rows with that visit ID become `browser_type = 1`, including archive rows. No rows are deleted and shared browser-dimension records are unchanged. Captured rows remain available as automated traffic even with Bots exclusion enabled. Later tracked frontend requests inherit the classification, including after transient eviction or disabling new detections. Signed JS updates and consent upgrades do not overwrite browser type. A new session starts with a fresh classification.

Short-lived WordPress transients hold bounded response timestamps and classification progress, without IPs, UAs or paths. A per-visit MySQL lock serializes counter updates across PHP workers. The observer writes its decision before reclassification; incomplete main/archive updates remain retryable and report diagnostics. Successful changes invalidate report and goal caches. After a successful whole-visit update, later requests update only their own row. An expired/evicted state is recovered from stored bot rows.

Settings setup reuses the existing `visit_id, dt, id` index on the analytics and archive tables. It creates missing indexes through online DDL from the protected admin save, never from a frontend request. If setup is unavailable, including servers that cannot add the index online, the previous settings remain saved with a visible warning. Indexes prepared before a partial setup failure can remain; subsequent saves are idempotent. Runtime queries force the visit index so a removed index produces a diagnostic instead of a full-table scan. State and readiness are scoped to the current blog and analytics destination. Uninstall removes the readiness markers and transient family.

There are no new dependencies, tables, columns or background jobs. Sites that have never enabled a rule perform no additional rule SQL. Prepared sites perform indexed classification lookups and short per-visit locking/counter operations; this also preserves existing flagged visits after new detections are disabled.

## Regression evidence

The new HTTP suite uses a disposable WordPress site and asserts database rows, positive human visit IDs and bot classifications. Requests use empty authentication state and explicit UAs. Each non-page test follows with an ordinary GET, preventing disabled tracking from producing a false pass.

Before production changes, 17 of 21 HTTP cases failed against development; the four working cases were the legacy prefetch controls. Afterward all 21 passed. Three added UA cases also failed first. The commerce tests independently failed on the two modern header variants with the original caller, then passed with the shared helper.

Fixtures required an Apache rewrite file and refreshing the product-CPT rewrite transient. The earlier invalid fixture runs are retained in the local evidence directory and are not counted as product regressions.

Unit coverage additionally checks malformed headers, false-positive token boundaries, normal desktop/mobile browsers, POST requests, calls outside the template hook, the explicit programmatic API, and both settings states for commerce attribution. The existing #417 cookieless/session tests and consent/API tests are included in regression validation.

The rule tests initially had an invalid settings fixture (missing the second WordPress nonce). That run is not evidence of a product failure. The corrected helper submits both nonces and asserts the save-success message. With the observer deliberately disabled, all five selected detection tests fail at the classification assertion, after successful settings saves and HTTP requests. Restoring it gives 67 passing HTTP regressions across #448, #417, server consent, explicit API, disabled JavaScript, and user exclusions.

New runtime checks cover cookie acceptance/refusal/disabled cookies, concurrent 404s, overlapping responses changed to HTTP 500 after tracking, first-hit encoded paths, isolated 404s, query-only path text, unrelated visitors, signed updates, consent denial and session expiry. The MySQL qualification script uses isolated tables and a separate analytics connection; it verifies archived history, setup idempotence, cache invalidation, mixed statuses, window expiry, repeated observations of a deduplicated row, configuration changes, and recovery after an intentionally removed archive index. It runs in CI's WordPress matrix.

A final HTTP regression reproduced double decoding through the legacy resource helper. The observer now captures the raw request URL and decodes each path once, preserving literal plus signs and percent bytes. Parsed patterns are passed as an array to the shared wildcard matcher so an encoded comma cannot become a second rule. The added negative controls failed before these corrections; the #448 HTTP suite now has 30 passing cases. A separate lock-contention check confirms that counter contention cannot resurrect an already automated visit.

## Operational limits and false-positive controls

- The prefetch-proxy and Gort fixes apply immediately. Administrators must enable and configure the scanner rules. Narrow paths such as `/.env`, `/.env.*`, `/ALFA_DATA/*` and the customer's exact scanner-only directories can catch the reported probes. A 404 threshold of 10 responses in 60 seconds catches a 27-error burst while leaving an isolated missing page alone.
- Requests served by a CDN/web server without reaching WordPress, or excluded from tracking, provide no observations. Put scanner-only paths in the new rule list when whole-visit classification is desired. Listing them only under resource exclusions discards those requests before evaluation.
- Reclassification completes at shutdown; a report read while a request is still in flight can briefly include its pageview. Database failures or lock timeouts are diagnosed rather than silently treated as completed classification. Transient eviction can reset an unfinished error counter; a completed decision survives in stored bot rows.
- The existing session identity is unchanged. Cookieless users sharing the same IP and UA can share a visit; their behavior therefore shares the same rule decision. Cookie-backed visits use their existing signed identities. No inference is made from Chrome version, missing referrer, or a one-page visit alone.
- Broad path patterns or low thresholds can classify legitimate activity as automated. Disabling rules does not undo stored decisions. There is no bulk historical repair or automatic reversal: old rows cannot prove every browser-like request was automated.
- This does not claim to identify the fifteen suspected distributed single-page crawls or to explain the entire reported sixfold increase. Network-wide settings need index preparation for each site's analytics destination; runtime never creates missing indexes.
