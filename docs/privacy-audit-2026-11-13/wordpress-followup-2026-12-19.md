# WordPress privacy follow-up — 19 December 2026

Reviewed Free 56235ef3432f213bb781cc25923528ef4046cc40 and Pro cec4df5ddf7d3920467cf8354b5d294a48b73a87 against the supplied “SlimStat Privacy Audit.md”, current code, WordPress APIs and the local WP Statistics implementations.

**Release qualification is blocked by a newly verified bundled-library licensing issue.** Green functional CI is not evidence that every bundled dependency meets WordPress.org rules. No default, saved setting, tracking decision, visitor identifier or retention policy is changed by this follow-up.

## Blocking finding: FingerprintJS redistribution (H2)

The shipped tracker/source map includes FingerprintJS 4.6.2. The installed dependency and [upstream version license](https://github.com/fingerprintjs/fingerprintjs/blob/v4.6.2/LICENSE) identify BUSL-1.1, with no additional use grant and conversion to MIT four years after that version's first release. npm's version metadata dates 4.6.2 to 10 April 2025; the stated conversion has not occurred in December 2026.

[WordPress.org guideline 1](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#1-plugins-must-be-compatible-with-the-gnu-general-public-license) requires GPL-compatible licensing for bundled dependencies. No separate GPL-compatible redistribution grant was found in the reviewed repository. A commercial use license alone should not be assumed to provide that grant.

Turning monitoring off or requiring consent does not change the license. The no-tracking-change requirement rules out silently replacing the implementation: fingerprint identity contributes to visitor/session grouping. Resolution requires documented compatible redistribution rights or explicit authorization for a replacement and its count/session migration. Do not remove the license notice, move the same library to a CDN, or claim that monitoring=false resolves this.

This supersedes the earlier “ready” assessment for the currently bundled Free package and its paired Pro rollout. Do not publish the earlier beta ZIPs as a release until resolved.

## Finding-by-finding disposition

| Item | Verified state and action |
| --- | --- |
| C4 — WordPress email requests | Core intentionally passes email and page to plugin callbacks. An account is not required: stored email-linked guest records can be processed. Free registers paged exporters and erasers for live/archive data; Pro registers AI privacy callbacks even without an active license. Core semantics are retained. |
| C4 — IP cleanup | This is selected-field cleanup, not complete erasure. IP, forwarded IP, username, email, fingerprint and visit hash can be cleared while URLs, event descriptions and labels remain. The old zero-match notice incorrectly claimed no personal data remained. Help, button and result wording now state the actual scope. |
| C4 — unfinished IP cleanup | Confirmed defect: related Ecommerce cleanup can return done=false with zero pageviews changed. At the request cap the UI previously took the zero-count branch and reported no personal data. It now honors done=false and asks the administrator to run again. |
| C4 — IP-only export | Not implemented. It is an additional feature, not a missing parameter in WordPress's native exporter contract. A shared IP or masked subnet is not proof of ownership. Do not export another visitor's records or broaden email requests into subnet matches. |
| H2 — fingerprint behavior | Vendor monitoring remains disabled; identifier collection remains consent-gated when consent checking is enabled. Upgraded sites with checking off retain that choice. Removing/replacing fingerprinting is unresolved because of the behavior constraint and the licensing blocker above. |
| C1 — upgrade consent | Existing settings and strict-counting defaults stay unchanged. The review notice, explicit Reduce data collection action and separate strict toggle are intentional. The preset does not silently enable strict mode or dismiss the review. An EU/UK question is not a native WordPress requirement or a reliable substitute for deciding purposes/legal basis; no geolocation-based policy switch is added. |
| C3 — archives | Existing archive retention is preserved. The destructive title and confirmation now say Delete active records and name what remains. The readme no longer recommends deleting every visitor's data or uninstalling to satisfy one person's request; it directs email-linked requests to core privacy tools. Automatic retroactive deletion is not introduced. |
| C3 — scheduler | WP-Cron or an administrator's server scheduler is required. Traffic-driven scheduling is normal WordPress behavior; configuring retention does not promise an exact execution time or storage-byte limit. |
| #466 — missing statistics signal | Confirmed integration gaps, not permission to assume consent. The tested matrix remains authoritative per version/configuration. Setup now links to the recorded matrix and manual instructions. No speculative adapters or grants are added for the ten unsupported banners. Account/licensed targets remain unverified. |
| WP Statistics parity | The follow-up adds an administrator-run check of live and archived pageview fields. It is read-only, bounded and resumable, and returns counts rather than visitor values. It does not scan every data store or automatically clean records. An opt-in URL allow-list remains outside this behavior-preserving change; current URL collection is unchanged. |
| C5 — expired token | Grant endpoints reject invalid/expired tokens; denial can revoke through REST/AJAX without a current token. Keep that protection. A cache-aware grant recovery flow is not implemented here. The built-in browser writes its choice before sending requests, so a direct endpoint 403 test alone does not establish that the visitor's entire banner click was rejected. |
| C5 — Real Cookie Banner | Current Settings offers SlimStat banner and WP Consent API. The old real_cookie_banner saved value is an alias, not a separate current dropdown option. The documented single-Statistics-service mapping remains manual and configuration-specific. |
| Other checks | PEX closing-timeout runs remain blocked, CodeRabbit's capacity limit is not a completed review, and Plugin Check's documented slug/commercial-updater findings remain visible. None becomes a pass through wording changes. |

The supplied audit's statements that the revocation AJAX action still requires a valid nonce and that a person without an account cannot use WordPress privacy tools are outdated/inaccurate. Masked/hashed addresses must not be used to guess an individual's identity. Privacy-friendly settings do not constitute a site's legal certification.

## WordPress compatibility

- Reuse the native [exporter contract](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/) and [eraser contract](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-eraser-to-your-plugin/), including batching, error reporting and unrelated-data preservation.
- Core handles email confirmation and its export/erase capabilities. The separate IP form retains its existing administrator permission, nonce, IP validation and request batch cap.
- [Nonces](https://developer.wordpress.org/apis/security/nonces/) expire and are not authorization. Do not weaken grant validation just to accommodate stale caches.
- Use [WP-Cron](https://developer.wordpress.org/plugins/cron/) for scheduled work; a server scheduler remains a deployment choice.
- Core has no fingerprinting API, universal CMP adapter, historical analytics personal-data scanner or automatic legal-basis decision. These cannot be claimed as built-in WordPress capabilities.
- Pro's updater finding is a distribution-policy issue for a separately distributed add-on, not a reason to break existing customer updates.

## Verification

- Before-fix regression reproduces the overbroad zero-match message. A deliberate removal of the new completion check makes the pending-cleanup regression fail.
- Seven focused suites pass: settings request/render, archive exports, erasure batching, consent cookies (46 assertions), consent migration gate, URL redaction and privacy audit controls.
- Real WordPress/MySQL suites pass: archived-only erasure, complete export, 1,001-event batching, error handling, independent archive retention, heatmap labels, concurrent cleanup, consent/session races and masked aggregate controls.
- Pro's real WordPress privacy suite passes: consent, AI account export/erasure, cache invalidation and private email attachment cleanup. Email transport is intercepted.
- Saved slimstat_options bytes match before/after the real WordPress checks.
- Full source gate passes; the commit gate repeats it on the final files. Updated E2E selectors preserve the existing field-clear/repeat-request assertions. Full PEX and the entire browser matrix are not repeated for this admin wording/status-only patch.

Raw logs and the original failing controls are retained in the workspace output privacy-wordpress-review-20261219. Final hosting/CI state belongs in the PR follow-up, not inferred from the previous head's green checks. No new release ZIP is qualified while the dependency license remains unresolved.

## Additional behavior-preserving fixes

The owner explicitly retained the current tracking behavior after the licensing review. FingerprintJS, consent defaults, visitor identification, URL filtering, saved settings and retention choices remain unchanged.

### Stored-pageview check

Settings → Privacy & GDPR → **Check stored pageviews** now starts an optional scan. Each request reads at most 250 pageviews, using the primary-key cursor and initial maximum ID rather than OFFSET. Live and archived pageviews are checked separately, including legacy archives without newer identity columns. New traffic after the scan starts is excluded. No visitor record is changed.

The results count IP fields (including masked and legacy integer addresses), email/username fields, fingerprints and hashes, URL credentials/known sensitive fields, and possible email addresses in selected URL/text fields. Personal values are neither displayed nor stored in scan progress. Progress uses a per-administrator, site-local expiring WordPress transient; it never changes `slimstat_options`. There is no frontend scan, scheduled scan, schema change or tracking-request write. Each successful administrator batch saves one bounded transient (value/expiry option writes without persistent object caching). Database failures stop the scan and retain the previous cursor.

The browser processes one batch at a time and supports pausing and resuming after reload. The native form also works without JavaScript. Permissions and POST nonce checks precede any scan. HTTP errors stop the loop instead of claiming completion.

Limits are shown with the results: selected pageview fields only; first 4,096 characters per field; counts describe records checked rather than unique people. Events, heatmap labels, Ecommerce records, Pro analyses, delivered emails, backups and server logs are not scanned. These stores retain their existing export/erasure handling. The scan is not a compliance certificate, historical rewrite or automatic cleanup. Administrators use the existing request and retention tools after review.

### Invalid email subjects

An empty email could previously reach Free's database callbacks and match anonymous records. Native WordPress normally validates the request first, so this is defensive callback validation, not a demonstrated anonymous web exploit. Free now matches Pro's existing behavior: empty, malformed or non-string email subjects return an empty completed result before any database access. This covers all eight pageview, event, heatmap and Ecommerce export/erase callbacks. Valid email requests and the separately validated IP cleanup path are unchanged.

Verification includes a before-fix failing callback regression, exact real-MySQL scan counts, legacy archives, oversized fields, records arriving during the scan, failed reads, and all eight invalid-subject callbacks. Four browser cases cover mobile pause/reload/resume, no-JavaScript operation, invalid nonces and failed requests. Free and Pro's real WordPress privacy suites pass together, with byte-identical saved settings.
