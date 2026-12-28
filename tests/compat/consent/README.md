# Free consent-plugin compatibility — 18 December 2026

See the [19 December follow-up](ADDED-PLUGINS.md) for the supplied Premium/Pro packages, FAZ, Zest and the Borlabs activation limit.

Nine native WP Consent API banners pass the complete cached consent flow. Real Cookie Banner Free also passes with the manual single-statistics-service mapping below. **This is not a claim that all 46 targets are compatible.** Ten local banners do not send a usable statistics grant, one notice-only setup is unqualified, fourteen packages need external setup, two packages are legal-text tools, and nine targets are outside this free local run.

## Build and test scope

Free **6.1.5 / e251ea67**, Pro **3.1.3 / 92f7bd7e**, WordPress **7.2**, PHP **8.2.36**, WP Consent API **2.1.0**, WP Super Cache **3.1.7**. All 37 official packages were installed and activated individually in a disposable database. Activation alone is not a pass. Existing Local sites and reference WP Statistics checkouts were not changed.

Every passing configuration was exercised with Free alone using native controls and cached Client tracking, then with licensed Pro and ad-blocker bypass. The paired run checked every stage below for each configuration: Before choice: zero pageviews/no tracking cookie. Accept: one pageview. Returning accepted: another pageview. Withdrawal and returning denial: no additional pageviews and no tracking cookie. A fresh visitor's rejection also recorded nothing. Previously authorized rows were retained. Paired heatmap writes occurred only after grant and stopped after withdrawal; tests explicitly dispatched pagehide to flush trusted clicks. Immediate-navigation batch delivery remains a separate unqualified limit.

The GPC and DNT browser tests used lab-only navigator emulation plus real CookieYes Accept All; no pageviews, tracking cookie or heatmap rows were recorded. Four direct server HTTP cases (no choice, explicit API cookie, Sec-GPC, DNT) passed; these protocol probes are not extra vendor qualifications.

An actual fresh **6.1.4 → 6.1.5** upgrade retained saved consent integration, banner choice, anonymization, tracking cookie choice, DNT, tracking mode, a custom 91-day retention setting, visitor consent and prior rows. Strict mode remained **off** on upgrade. Withdrawal still stopped tracking and cleared the cookie. An initial incorrect installer path was retained as failed evidence; the corrected run verified the installed version before evaluating results.

## Safe setup for a new site

1. Activate the chosen CMP and WP Consent API. Configure an explicit Statistics/Analytics choice, initially denied, and a visible preferences control that remains available after dismissal.
2. In SlimStat Privacy, enable **Require visitor consent**, select **WP Consent API**, and enable **Wait for consent before any analytics** when no pre-consent counting is wanted. Keep SlimStat's own banner off when the external CMP owns the choice.
3. Use **Client** tracking with a page cache. Server tracking is for uncached pages. Purge full-page/CDN caches after installing the update or changing integration settings.
4. Test no choice, accept, reject, returning visitors and withdrawal in a fresh browser. Check both the tracking cookie and new records. A plugin name, API availability or a scanner entry is not proof of correct consent behavior.

A script blocker alone is **not** a consent source. Releasing `wp_slimstat` or the hashed bypass script cannot override SlimStat's consent gate. Google Consent Mode does not by itself supply WP Consent API statistics consent. Do not disable the gate to make a banner appear compatible.

## Existing installations

Install the matching Free/Pro updates, preserve your current saved choices, clear caches and review the Privacy settings. The new strict option is not silently enabled. Decide whether to enable it after testing; it can reduce counts. Keep a working preferences link. Changes stop future collection according to the selected mode; they do not erase historical records, backups or exported copies. Use the existing retention and WordPress privacy tools for those records.

## Free Real Cookie Banner mapping

This test used exactly one optional analytics service: **SlimStat Analytics**, in Statistics. Its free custom-service fields were configured as follows, with WP Consent API loaded:

Opt-in code:
```html
<script>if (typeof window.wp_set_consent === "function") { window.wp_set_consent("statistics", "allow"); }</script>
```

Opt-out code:
```html
<script>if (typeof window.wp_set_consent === "function") { window.wp_set_consent("statistics", "deny"); }</script>
```

Add `[rcb-consent type="change" tag="button" text="Cookie Settings"]` to a persistent visible location. Declare `slimstat_tracking_code` as optional analytics, using the site's configured session duration (1800 seconds in this test).

**The API category is shared by all statistics consumers.** Do not reuse this per-service mapping on a site with independently selectable analytics services unless the category mapping is designed and tested for all of them. Only this single-service configuration and accept-all/reject-all lifecycle are qualified. No paid template or blocker is needed for this tested setup.

WPConsent likewise needed an explicitly declared Statistics service/cookie so the visitor could see and switch off analytics in its preferences modal. The presence of WP Consent API registration did not automatically populate the banner's cookie inventory.

## Results

| Plugin | Version | Result | Configuration / limit |
| --- | --- | --- | --- |
| CookieYes (CookieYes Ltd) | 3.6.0 | PASS: native WP Consent API | Local banner; analytics consent; retain the floating preferences control. |
| Complianz (Really Simple Plugins) | 7.5.9 | PASS: native WP Consent API | Free wizard: EU as the worldwide rule; statistics need consent; enable banner and manage-consent control. |
| Cookie Notice & Compliance (Hu-manity.co) | 3.1.24 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| CookieAdmin (Softaculous) | 1.2.8 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| GDPR Cookie Compliance (Moove Agency) | 5.3.2 | PASS: native WP Consent API | Enable Analytics, reject and floating settings controls; Analytics disabled on first visit. Withdrawal tested by switching Analytics off and saving. |
| WPConsent (Awesome Motive) | 1.2.2 | PASS: native WP Consent API | Enable banner; default consent denied; register SlimStat under Statistics with slimstat_tracking_code; add [wpconsent_preferences_button]. Withdrawal tested using the Statistics switch. |
| iubenda (iubenda) | 3.13.8 | UNVERIFIED: external setup | Needs configured iubenda site/policy/banner settings; no connected banner supplied. |
| Real Cookie Banner (devowl.io) | 5.5.0 | PASS with manual service mapping | Conditional: free custom SlimStat Statistics service, explicit opt-in/opt-out WP Consent API callbacks and [rcb-consent type="change" tag="button" text="Cookie Settings"]. Not automatic integration. |
| Cookiebot (Usercentrics) | 4.8.2 | UNVERIFIED: external setup | Needs a configured Cookiebot account/domain group. A free plugin or free account is not a tested banner. |
| SureCookie (Brainstorm Force) | 1.9.0 | PASS: native WP Consent API | Add [surecookie_reconsent_button] so a saved choice can be changed. |
| Termly (Termly Inc.) | 3.3.1 | UNVERIFIED: external setup | Termly 3.x requires account/API-key connection and an enabled site banner. |
| Cookiez (Elementor) | 0.0.13 | UNVERIFIED: external setup | Banner execution requires an active Elementor account connection; no license/account flags were bypassed. |
| Beautiful Cookie Consent Banner (Nikel) | 4.11.0 | PASS: native WP Consent API | Enable the banner, choose opt-in and map its allowed choice to WP Consent API Statistics; add [cc_show_cookie_banner_nsc_bar]. |
| Pressidium Cookie Consent (Pressidium) | 1.9.2 | PASS: native WP Consent API | Use the Analytics category. Add a visible button with data-cc="c-settings" to reopen preferences. |
| Cookie Script (Objectis) | 1.4.4 | UNVERIFIED: external setup | Account-free mode exists, but this package obtains banner code through a remote scan. The local loopback site cannot be scanned externally; no hosted test domain was published. |
| WP Legal Pages (WPEKA) | 3.8.5 | NOT A CONSENT BANNER | Current package generates or synchronizes legal pages. Use a separate CMP; WPLP Cookie Consent is tested separately. |
| WP DSGVO Tools (shapepress) | 3.1.40 | NOT QUALIFIED: notice only | Free notice/acknowledgment inspected. No optional SlimStat analytics service or WP Consent API bridge configured; not a qualified consent source. |
| WF Cookie Consent | 1.3 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| Cookie Bar | 2.3 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| GDPR (Trew Knowledge) | 2.1.2 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| WPLP Cookie Consent (WPEKA) | 4.5.2 | PASS: native WP Consent API | WPLP banner with its Cookie Settings/show-again control enabled. |
| Axeptio | 2.6.5 | UNVERIFIED: external setup | Needs a published Axeptio project/client ID and banner configuration. |
| Termageddon + Usercentrics | 1.14.6 | UNVERIFIED: external setup | Needs Usercentrics SettingsID from the configured Termageddon integration. |
| My Agile Privacy (Formula Agile) | 3.4.1 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| Simple GDPR Cookie Compliance (themebeez) | 2.0.2 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| Cookie Notice and Consent Banner | 1.8.1 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| Lightweight Cookie Notice (DAEXT) | 1.23 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| consentmanager (iubenda group) | 3.1.2 | UNVERIFIED: external setup | Needs configured consentmanager CMP Code-ID. |
| CCM19 (Papoo Software & Media) | 1.1.11 | UNVERIFIED: external setup | Needs dashboard embed code from a configured CCM19 account, including its available free account. |
| UniConsent (Transfon) | 1.8.0 | PASS: native WP Consent API | Account-free Cookie categories mode; worldwide banner and privacy-settings control. Loads vendor-hosted SDK; no account or paid package used. |
| CookieHub (CookieHub ehf) | 1.2.5 | UNVERIFIED: external setup | Needs a configured domain code from CookieHub. |
| Cookie Control (Civic UK) | 1.56 | UNVERIFIED: external setup | Even the free edition needs an API key registered for the test host. |
| GetTerms (GetTerms) | 1.7 | UNVERIFIED: external setup | Needs an account token and configured compliance pack; current package does not require WP Consent API by default. |
| Cookie Information | 2.2.3 | UNVERIFIED: external setup | Needs account/domain configuration; a time-limited trial is not a qualified permanently free setup. |
| Consent Collector JP (YP Support) | 1.0.4 | GAP: no statistics grant | Native acceptance does not publish a usable statistics grant; strict SlimStat remains blocked. See issue #466. |
| Cookie Optimizer (Medipartner) | 1.0.19 | UNVERIFIED: external setup | Needs first activation key validation before the banner is enabled. No activation-key checks were bypassed. |
| Borlabs Cookie (Borlabs, DE) | — | OUTSIDE FREE LOCAL SCOPE | Paid Borlabs package required. |
| eRecht24 Consent Manager (eRecht24, DE) | 4.1.3 | NOT A CONSENT BANNER | Current eRecht24 package supplies legal texts; this does not qualify eRecht24 Consent Manager. |
| Usercentrics Web CMP (Usercentrics, DE) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| CookieFirst (Digital Data Solutions, NL) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| Osano (US) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| Didomi (FR) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| Secure Privacy (DK) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| Clym (US) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| Seers (UK) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |
| webtru (DataSign, JP) | — | OUTSIDE FREE LOCAL SCOPE | Separately configured hosted script; not a downloadable free local banner in this run. |

## Remaining work and limits

- Missing local-banner integrations are tracked in [issue #466](https://github.com/wp-slimstat/wp-slimstat/issues/466). Strict mode fails closed; these banners must not be advertised as working analytics sources. Acknowledgment-only notices cannot replace a consent manager. Use SlimStat's own banner as the analytics consent source or a tested CMP until an adapter is validated.
- CookieScript offers account-free operation but obtains its script through a remote site scan; the isolated loopback site is not externally scannable. No public staging site was published. UniConsent's account-free mode was tested successfully.
- Free connectors that require a domain/account/key are not automatically paid-only products. No accounts, trial subscriptions, purchases or third-party activation-key bypasses were used.
- Cookie Rocks Audit remains distinct from Cookie Rocks Pro. The actual paid banner is still unverified under [issue #465](https://github.com/wp-slimstat/wp-slimstat/issues/465).
- Multi-region rules, geolocation, multiple independent analytics services, every browser/CDN, paid editions and a site's legal basis/disclosures are not certified by these tests.

No third-party source was modified. No tracking runtime change was needed for the passing configurations. Exact package hashes, per-stage SQL/cookie observations and configuration scripts are retained in the local test report.
