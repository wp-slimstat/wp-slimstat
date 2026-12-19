# Privacy PR screenshots — Free vs. Pro

Full-page browser captures for [Free PR #414](https://github.com/wp-slimstat/wp-slimstat/pull/414) and [Pro PR #70](https://github.com/wp-slimstat/wp-slimstat-pro/pull/70), captured on December 19, 2026. **81 PNGs: 39 Free and 42 Pro.** Select an image to open its full resolution.

| Source | Captured commit |
| --- | --- |
| Free | `044dd7a32c45bbc02bd3c5138187f947e52ede33` |
| Pro, alongside that Free commit | `92f7bd7e8c38ffc9d7345bd8023bf3067bdd1f39` |

This evidence branch contains screenshots and their index only. It does not change either reviewed PR branch.

## What the comparison shows

| Area | Free | Pro |
| --- | --- | --- |
| Privacy setup, consent choices, IP controls, retention and personal-data guidance | Included | Same shared controls |
| Upgrading an existing site | Saved choices shown with an optional reduction action and separate reminder dismissal | Same workflow |
| Visitor consent | Built-in banner, decline, accept, reopen and withdrawal | Same workflow |
| Report privacy | Synthetic identifiers shown to administrators and masked for the author viewer | Same masking, including Pages by user |
| Paid-feature entry | Benefit description, upgrade action and existing-customer activation path | Available heatmap, export and external-database settings |
| Additional data flows | No Pro configuration | Email recipients, AI provider/saved analyses and extended policy disclosures |

## Capture conditions and limits

- Disposable local WordPress 7.2 / PHP 8.2.36 environment. Desktop viewport: 1440 × 1000; mobile: 390 × 844; device scale: 1. PNGs use native full-page capture. Page content was not cropped, recolored or retouched. Native sticky controls remain visible.
- Fresh-install and upgrade **settings states were constructed on the disposable site**. These images do not constitute a clean-install or migration test. The reduced-collection button and subsequent reminder-dismissal button were actually clicked.
- Visitor screenshots follow real built-in-banner interactions. After responses settled, both editions had `slimstat_gdpr_consent` and no `slimstat_tracking_code` following withdrawal. Cookie names, never cookie values, are recorded in the manifest. The demo page intentionally includes both a shortcode button and the automatic footer Privacy settings button.
- Report rows use a synthetic visitor (`203.0.113.8`, `demo-visitor`, `visitor@example.test`) and local test visits. The author view is restricted to that author's data. The access-log HTML was checked for absence of the synthetic IP, name and email before capture. Masking does not erase stored records.
- Pro licensing uses the local CI license fixture, not a customer's license. The invalid-license screen uses matching invalid entitlement and license-status cache fixtures. No purchase, activation against the live service, email delivery, AI provider call, data-erasure request or export request was initiated for these captures.
- WordPress preserves removed plugins' policy text: the Free policy guide therefore includes a historical Pro disclosure marked Removed. Pro's guide shows its active disclosure. The visible WooCommerce Action Scheduler notice belongs to the cron-disabled test environment; optional geolocation/Browscap databases are not installed. These notices have not been hidden.
- These screenshots cover the visible privacy-related pages and workflows. They do not prove every backend behavior changed by the PRs, GDPR compliance, retention-job execution, exported-file redaction, or compatibility with every consent plugin. Tracking-method pictures show configuration states. The visitor flow uses the built-in banner; the WP Consent API screen shows source selection, not a third-party banner qualification. Actual Cookie Rocks Pro banner testing is not claimed.

## Complete screenshot index

Each pair below opens the original full-page PNG. The expandable gallery following the index embeds the same images.

| Scenario | Free | Pro |
| --- | --- | --- |
| Fresh-default privacy settings (simulated new-install configuration) | [PNG](screenshots/free-01-new-install.png) | [PNG](screenshots/pro-01-new-install.png) |
| Setup steps, visitor checklist and personal-data guidance expanded | [PNG](screenshots/free-02-guide-expanded.png) | [PNG](screenshots/pro-02-guide-expanded.png) |
| Dashboard upgrade reminder | [PNG](screenshots/free-03-upgrade-notice.png) | [PNG](screenshots/pro-03-upgrade-notice.png) |
| Existing-site settings before opting into reduced collection | [PNG](screenshots/free-04-upgrade-settings.png) | [PNG](screenshots/pro-04-upgrade-settings.png) |
| After selecting Reduce data collection; reminder remains | [PNG](screenshots/free-05-reduced-collection.png) | [PNG](screenshots/pro-05-reduced-collection.png) |
| After explicitly dismissing the review reminder | [PNG](screenshots/free-06-reminder-dismissed.png) | [PNG](screenshots/pro-06-reminder-dismissed.png) |
| Privacy settings with consent-only counting and built-in banner | [PNG](screenshots/free-07-strict-consent.png) | [PNG](screenshots/pro-07-strict-consent.png) |
| Personal-data request guidance and IP erasure warning | [PNG](screenshots/free-08-personal-data-request.png) | [PNG](screenshots/pro-08-personal-data-request.png) |
| Full privacy settings on a 390 px mobile viewport | [PNG](screenshots/free-09-privacy-mobile.png) | [PNG](screenshots/pro-09-privacy-mobile.png) |
| Consent-only mode without a source: no visits counted | [PNG](screenshots/free-10-source-missing.png) | [PNG](screenshots/pro-10-source-missing.png) |
| WP Consent API selected as the consent source | [PNG](screenshots/free-11-wp-consent-api.png) | [PNG](screenshots/pro-11-wp-consent-api.png) |
| General privacy status with ad-blocker bypass tracking configured | [PNG](screenshots/free-12-general-adblock_bypass.png) | [PNG](screenshots/pro-12-general-adblock_bypass.png) |
| General privacy status with AJAX tracking configured | [PNG](screenshots/free-12-general-ajax.png) | [PNG](screenshots/pro-12-general-ajax.png) |
| General privacy status with REST tracking configured | [PNG](screenshots/free-12-general-rest.png) | [PNG](screenshots/pro-12-general-rest.png) |
| General privacy status with server-side tracking configured | [PNG](screenshots/free-12-general-server.png) | [PNG](screenshots/pro-12-general-server.png) |
| Tracking mode and transport controls: ad-blocker bypass | [PNG](screenshots/free-12-tracking-adblock_bypass.png) | [PNG](screenshots/pro-12-tracking-adblock_bypass.png) |
| Tracking mode and transport controls: AJAX | [PNG](screenshots/free-12-tracking-ajax.png) | [PNG](screenshots/pro-12-tracking-ajax.png) |
| Tracking mode and transport controls: REST | [PNG](screenshots/free-12-tracking-rest.png) | [PNG](screenshots/pro-12-tracking-rest.png) |
| Tracking mode and transport controls: server-side | [PNG](screenshots/free-12-tracking-server.png) | [PNG](screenshots/pro-12-tracking-server.png) |
| Report access, management permissions and REST API | [PNG](screenshots/free-13-access-security.png) | [PNG](screenshots/pro-13-access-security.png) |
| Advanced, external-page and third-party settings | [PNG](screenshots/free-13-advanced.png) | [PNG](screenshots/pro-13-advanced.png) |
| Visitor, page and event exclusions | [PNG](screenshots/free-13-exclusions.png) | [PNG](screenshots/pro-13-exclusions.png) |
| Free license guidance versus active Pro license | [PNG](screenshots/free-13-license.png) | [PNG](screenshots/pro-13-license.png) |
| Data maintenance, reset and uninstall controls | [PNG](screenshots/free-13-maintenance.png) | [PNG](screenshots/pro-13-maintenance.png) |
| Free upgrade/activation entry versus available Pro options | [PNG](screenshots/free-13-pro-options.png) | [PNG](screenshots/pro-13-pro-options.png) |
| Reports and display settings | [PNG](screenshots/free-13-reports.png) | [PNG](screenshots/pro-13-reports.png) |
| Tracking and geolocation settings | [PNG](screenshots/free-13-tracking-geolocation.png) | [PNG](screenshots/pro-13-tracking-geolocation.png) |
| WordPress privacy policy guide overview | [PNG](screenshots/free-14-policy-guide.png) | [PNG](screenshots/pro-14-policy-guide.png) |
| Expanded SlimStat privacy-policy disclosures | [PNG](screenshots/free-14-policy-guide-expanded.png) | [PNG](screenshots/pro-14-policy-guide-expanded.png) |
| WordPress Erase Personal Data request screen | [PNG](screenshots/free-15-erase.png) | [PNG](screenshots/pro-15-erase.png) |
| WordPress Export Personal Data request screen | [PNG](screenshots/free-15-export.png) | [PNG](screenshots/pro-15-export.png) |
| Pro AI provider and saved-analysis settings | — | [PNG](screenshots/pro-16-ai-settings.png) |
| Pro email reports, recipients and scheduling | — | [PNG](screenshots/pro-16-email-reports.png) |
| Pro invalid-license recovery (local fixture) | — | [PNG](screenshots/pro-17-locked-license.png) |
| Visitor banner before a choice | [PNG](screenshots/free-18-banner-before.png) | [PNG](screenshots/pro-18-banner-before.png) |
| Visitor after declining analytics | [PNG](screenshots/free-19-banner-declined.png) | [PNG](screenshots/pro-19-banner-declined.png) |
| Visitor reopens Privacy settings | [PNG](screenshots/free-20-banner-reopened.png) | [PNG](screenshots/pro-20-banner-reopened.png) |
| Visitor after accepting analytics | [PNG](screenshots/free-21-banner-accepted.png) | [PNG](screenshots/pro-21-banner-accepted.png) |
| Visitor after withdrawing consent | [PNG](screenshots/free-22-banner-withdrawn.png) | [PNG](screenshots/pro-22-banner-withdrawn.png) |
| Visitor consent banner on mobile | [PNG](screenshots/free-23-banner-mobile.png) | [PNG](screenshots/pro-23-banner-mobile.png) |
| Administrator report with synthetic visitor identifiers | [PNG](screenshots/free-24-report-administrator.png) | [PNG](screenshots/pro-24-report-administrator.png) |
| Author report with visitor identifiers masked | [PNG](screenshots/free-25-report-viewer-masked.png) | [PNG](screenshots/pro-25-report-viewer-masked.png) |

## Full-page gallery

<details>
<summary>Fresh-default privacy settings (simulated new-install configuration)</summary>

| Free | Pro |
| --- | --- |
| [![Free: Fresh-default privacy settings (simulated new-install configuration)](screenshots/free-01-new-install.png)](screenshots/free-01-new-install.png) | [![Pro: Fresh-default privacy settings (simulated new-install configuration)](screenshots/pro-01-new-install.png)](screenshots/pro-01-new-install.png) |

</details>


<details>
<summary>Setup steps, visitor checklist and personal-data guidance expanded</summary>

| Free | Pro |
| --- | --- |
| [![Free: Setup steps, visitor checklist and personal-data guidance expanded](screenshots/free-02-guide-expanded.png)](screenshots/free-02-guide-expanded.png) | [![Pro: Setup steps, visitor checklist and personal-data guidance expanded](screenshots/pro-02-guide-expanded.png)](screenshots/pro-02-guide-expanded.png) |

</details>


<details>
<summary>Dashboard upgrade reminder</summary>

| Free | Pro |
| --- | --- |
| [![Free: Dashboard upgrade reminder](screenshots/free-03-upgrade-notice.png)](screenshots/free-03-upgrade-notice.png) | [![Pro: Dashboard upgrade reminder](screenshots/pro-03-upgrade-notice.png)](screenshots/pro-03-upgrade-notice.png) |

</details>


<details>
<summary>Existing-site settings before opting into reduced collection</summary>

| Free | Pro |
| --- | --- |
| [![Free: Existing-site settings before opting into reduced collection](screenshots/free-04-upgrade-settings.png)](screenshots/free-04-upgrade-settings.png) | [![Pro: Existing-site settings before opting into reduced collection](screenshots/pro-04-upgrade-settings.png)](screenshots/pro-04-upgrade-settings.png) |

</details>


<details>
<summary>After selecting Reduce data collection; reminder remains</summary>

| Free | Pro |
| --- | --- |
| [![Free: After selecting Reduce data collection; reminder remains](screenshots/free-05-reduced-collection.png)](screenshots/free-05-reduced-collection.png) | [![Pro: After selecting Reduce data collection; reminder remains](screenshots/pro-05-reduced-collection.png)](screenshots/pro-05-reduced-collection.png) |

</details>


<details>
<summary>After explicitly dismissing the review reminder</summary>

| Free | Pro |
| --- | --- |
| [![Free: After explicitly dismissing the review reminder](screenshots/free-06-reminder-dismissed.png)](screenshots/free-06-reminder-dismissed.png) | [![Pro: After explicitly dismissing the review reminder](screenshots/pro-06-reminder-dismissed.png)](screenshots/pro-06-reminder-dismissed.png) |

</details>


<details>
<summary>Privacy settings with consent-only counting and built-in banner</summary>

| Free | Pro |
| --- | --- |
| [![Free: Privacy settings with consent-only counting and built-in banner](screenshots/free-07-strict-consent.png)](screenshots/free-07-strict-consent.png) | [![Pro: Privacy settings with consent-only counting and built-in banner](screenshots/pro-07-strict-consent.png)](screenshots/pro-07-strict-consent.png) |

</details>


<details>
<summary>Personal-data request guidance and IP erasure warning</summary>

| Free | Pro |
| --- | --- |
| [![Free: Personal-data request guidance and IP erasure warning](screenshots/free-08-personal-data-request.png)](screenshots/free-08-personal-data-request.png) | [![Pro: Personal-data request guidance and IP erasure warning](screenshots/pro-08-personal-data-request.png)](screenshots/pro-08-personal-data-request.png) |

</details>


<details>
<summary>Full privacy settings on a 390 px mobile viewport</summary>

| Free | Pro |
| --- | --- |
| [![Free: Full privacy settings on a 390 px mobile viewport](screenshots/free-09-privacy-mobile.png)](screenshots/free-09-privacy-mobile.png) | [![Pro: Full privacy settings on a 390 px mobile viewport](screenshots/pro-09-privacy-mobile.png)](screenshots/pro-09-privacy-mobile.png) |

</details>


<details>
<summary>Consent-only mode without a source: no visits counted</summary>

| Free | Pro |
| --- | --- |
| [![Free: Consent-only mode without a source: no visits counted](screenshots/free-10-source-missing.png)](screenshots/free-10-source-missing.png) | [![Pro: Consent-only mode without a source: no visits counted](screenshots/pro-10-source-missing.png)](screenshots/pro-10-source-missing.png) |

</details>


<details>
<summary>WP Consent API selected as the consent source</summary>

| Free | Pro |
| --- | --- |
| [![Free: WP Consent API selected as the consent source](screenshots/free-11-wp-consent-api.png)](screenshots/free-11-wp-consent-api.png) | [![Pro: WP Consent API selected as the consent source](screenshots/pro-11-wp-consent-api.png)](screenshots/pro-11-wp-consent-api.png) |

</details>


<details>
<summary>General privacy status with ad-blocker bypass tracking configured</summary>

| Free | Pro |
| --- | --- |
| [![Free: General privacy status with ad-blocker bypass tracking configured](screenshots/free-12-general-adblock_bypass.png)](screenshots/free-12-general-adblock_bypass.png) | [![Pro: General privacy status with ad-blocker bypass tracking configured](screenshots/pro-12-general-adblock_bypass.png)](screenshots/pro-12-general-adblock_bypass.png) |

</details>


<details>
<summary>General privacy status with AJAX tracking configured</summary>

| Free | Pro |
| --- | --- |
| [![Free: General privacy status with AJAX tracking configured](screenshots/free-12-general-ajax.png)](screenshots/free-12-general-ajax.png) | [![Pro: General privacy status with AJAX tracking configured](screenshots/pro-12-general-ajax.png)](screenshots/pro-12-general-ajax.png) |

</details>


<details>
<summary>General privacy status with REST tracking configured</summary>

| Free | Pro |
| --- | --- |
| [![Free: General privacy status with REST tracking configured](screenshots/free-12-general-rest.png)](screenshots/free-12-general-rest.png) | [![Pro: General privacy status with REST tracking configured](screenshots/pro-12-general-rest.png)](screenshots/pro-12-general-rest.png) |

</details>


<details>
<summary>General privacy status with server-side tracking configured</summary>

| Free | Pro |
| --- | --- |
| [![Free: General privacy status with server-side tracking configured](screenshots/free-12-general-server.png)](screenshots/free-12-general-server.png) | [![Pro: General privacy status with server-side tracking configured](screenshots/pro-12-general-server.png)](screenshots/pro-12-general-server.png) |

</details>


<details>
<summary>Tracking mode and transport controls: ad-blocker bypass</summary>

| Free | Pro |
| --- | --- |
| [![Free: Tracking mode and transport controls: ad-blocker bypass](screenshots/free-12-tracking-adblock_bypass.png)](screenshots/free-12-tracking-adblock_bypass.png) | [![Pro: Tracking mode and transport controls: ad-blocker bypass](screenshots/pro-12-tracking-adblock_bypass.png)](screenshots/pro-12-tracking-adblock_bypass.png) |

</details>


<details>
<summary>Tracking mode and transport controls: AJAX</summary>

| Free | Pro |
| --- | --- |
| [![Free: Tracking mode and transport controls: AJAX](screenshots/free-12-tracking-ajax.png)](screenshots/free-12-tracking-ajax.png) | [![Pro: Tracking mode and transport controls: AJAX](screenshots/pro-12-tracking-ajax.png)](screenshots/pro-12-tracking-ajax.png) |

</details>


<details>
<summary>Tracking mode and transport controls: REST</summary>

| Free | Pro |
| --- | --- |
| [![Free: Tracking mode and transport controls: REST](screenshots/free-12-tracking-rest.png)](screenshots/free-12-tracking-rest.png) | [![Pro: Tracking mode and transport controls: REST](screenshots/pro-12-tracking-rest.png)](screenshots/pro-12-tracking-rest.png) |

</details>


<details>
<summary>Tracking mode and transport controls: server-side</summary>

| Free | Pro |
| --- | --- |
| [![Free: Tracking mode and transport controls: server-side](screenshots/free-12-tracking-server.png)](screenshots/free-12-tracking-server.png) | [![Pro: Tracking mode and transport controls: server-side](screenshots/pro-12-tracking-server.png)](screenshots/pro-12-tracking-server.png) |

</details>


<details>
<summary>Report access, management permissions and REST API</summary>

| Free | Pro |
| --- | --- |
| [![Free: Report access, management permissions and REST API](screenshots/free-13-access-security.png)](screenshots/free-13-access-security.png) | [![Pro: Report access, management permissions and REST API](screenshots/pro-13-access-security.png)](screenshots/pro-13-access-security.png) |

</details>


<details>
<summary>Advanced, external-page and third-party settings</summary>

| Free | Pro |
| --- | --- |
| [![Free: Advanced, external-page and third-party settings](screenshots/free-13-advanced.png)](screenshots/free-13-advanced.png) | [![Pro: Advanced, external-page and third-party settings](screenshots/pro-13-advanced.png)](screenshots/pro-13-advanced.png) |

</details>


<details>
<summary>Visitor, page and event exclusions</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor, page and event exclusions](screenshots/free-13-exclusions.png)](screenshots/free-13-exclusions.png) | [![Pro: Visitor, page and event exclusions](screenshots/pro-13-exclusions.png)](screenshots/pro-13-exclusions.png) |

</details>


<details>
<summary>Free license guidance versus active Pro license</summary>

| Free | Pro |
| --- | --- |
| [![Free: Free license guidance versus active Pro license](screenshots/free-13-license.png)](screenshots/free-13-license.png) | [![Pro: Free license guidance versus active Pro license](screenshots/pro-13-license.png)](screenshots/pro-13-license.png) |

</details>


<details>
<summary>Data maintenance, reset and uninstall controls</summary>

| Free | Pro |
| --- | --- |
| [![Free: Data maintenance, reset and uninstall controls](screenshots/free-13-maintenance.png)](screenshots/free-13-maintenance.png) | [![Pro: Data maintenance, reset and uninstall controls](screenshots/pro-13-maintenance.png)](screenshots/pro-13-maintenance.png) |

</details>


<details>
<summary>Free upgrade/activation entry versus available Pro options</summary>

| Free | Pro |
| --- | --- |
| [![Free: Free upgrade/activation entry versus available Pro options](screenshots/free-13-pro-options.png)](screenshots/free-13-pro-options.png) | [![Pro: Free upgrade/activation entry versus available Pro options](screenshots/pro-13-pro-options.png)](screenshots/pro-13-pro-options.png) |

</details>


<details>
<summary>Reports and display settings</summary>

| Free | Pro |
| --- | --- |
| [![Free: Reports and display settings](screenshots/free-13-reports.png)](screenshots/free-13-reports.png) | [![Pro: Reports and display settings](screenshots/pro-13-reports.png)](screenshots/pro-13-reports.png) |

</details>


<details>
<summary>Tracking and geolocation settings</summary>

| Free | Pro |
| --- | --- |
| [![Free: Tracking and geolocation settings](screenshots/free-13-tracking-geolocation.png)](screenshots/free-13-tracking-geolocation.png) | [![Pro: Tracking and geolocation settings](screenshots/pro-13-tracking-geolocation.png)](screenshots/pro-13-tracking-geolocation.png) |

</details>


<details>
<summary>WordPress privacy policy guide overview</summary>

| Free | Pro |
| --- | --- |
| [![Free: WordPress privacy policy guide overview](screenshots/free-14-policy-guide.png)](screenshots/free-14-policy-guide.png) | [![Pro: WordPress privacy policy guide overview](screenshots/pro-14-policy-guide.png)](screenshots/pro-14-policy-guide.png) |

</details>


<details>
<summary>Expanded SlimStat privacy-policy disclosures</summary>

| Free | Pro |
| --- | --- |
| [![Free: Expanded SlimStat privacy-policy disclosures](screenshots/free-14-policy-guide-expanded.png)](screenshots/free-14-policy-guide-expanded.png) | [![Pro: Expanded SlimStat privacy-policy disclosures](screenshots/pro-14-policy-guide-expanded.png)](screenshots/pro-14-policy-guide-expanded.png) |

</details>


<details>
<summary>WordPress Erase Personal Data request screen</summary>

| Free | Pro |
| --- | --- |
| [![Free: WordPress Erase Personal Data request screen](screenshots/free-15-erase.png)](screenshots/free-15-erase.png) | [![Pro: WordPress Erase Personal Data request screen](screenshots/pro-15-erase.png)](screenshots/pro-15-erase.png) |

</details>


<details>
<summary>WordPress Export Personal Data request screen</summary>

| Free | Pro |
| --- | --- |
| [![Free: WordPress Export Personal Data request screen](screenshots/free-15-export.png)](screenshots/free-15-export.png) | [![Pro: WordPress Export Personal Data request screen](screenshots/pro-15-export.png)](screenshots/pro-15-export.png) |

</details>


<details>
<summary>Pro AI provider and saved-analysis settings</summary>

| Free | Pro |
| --- | --- |
| Pro-only configuration; shared privacy controls are included in Free. | [![Pro: Pro AI provider and saved-analysis settings](screenshots/pro-16-ai-settings.png)](screenshots/pro-16-ai-settings.png) |

</details>


<details>
<summary>Pro email reports, recipients and scheduling</summary>

| Free | Pro |
| --- | --- |
| Pro-only configuration; shared privacy controls are included in Free. | [![Pro: Pro email reports, recipients and scheduling](screenshots/pro-16-email-reports.png)](screenshots/pro-16-email-reports.png) |

</details>


<details>
<summary>Pro invalid-license recovery (local fixture)</summary>

| Free | Pro |
| --- | --- |
| Pro-only configuration; shared privacy controls are included in Free. | [![Pro: Pro invalid-license recovery (local fixture)](screenshots/pro-17-locked-license.png)](screenshots/pro-17-locked-license.png) |

</details>


<details>
<summary>Visitor banner before a choice</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor banner before a choice](screenshots/free-18-banner-before.png)](screenshots/free-18-banner-before.png) | [![Pro: Visitor banner before a choice](screenshots/pro-18-banner-before.png)](screenshots/pro-18-banner-before.png) |

</details>


<details>
<summary>Visitor after declining analytics</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor after declining analytics](screenshots/free-19-banner-declined.png)](screenshots/free-19-banner-declined.png) | [![Pro: Visitor after declining analytics](screenshots/pro-19-banner-declined.png)](screenshots/pro-19-banner-declined.png) |

</details>


<details>
<summary>Visitor reopens Privacy settings</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor reopens Privacy settings](screenshots/free-20-banner-reopened.png)](screenshots/free-20-banner-reopened.png) | [![Pro: Visitor reopens Privacy settings](screenshots/pro-20-banner-reopened.png)](screenshots/pro-20-banner-reopened.png) |

</details>


<details>
<summary>Visitor after accepting analytics</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor after accepting analytics](screenshots/free-21-banner-accepted.png)](screenshots/free-21-banner-accepted.png) | [![Pro: Visitor after accepting analytics](screenshots/pro-21-banner-accepted.png)](screenshots/pro-21-banner-accepted.png) |

</details>


<details>
<summary>Visitor after withdrawing consent</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor after withdrawing consent](screenshots/free-22-banner-withdrawn.png)](screenshots/free-22-banner-withdrawn.png) | [![Pro: Visitor after withdrawing consent](screenshots/pro-22-banner-withdrawn.png)](screenshots/pro-22-banner-withdrawn.png) |

</details>


<details>
<summary>Visitor consent banner on mobile</summary>

| Free | Pro |
| --- | --- |
| [![Free: Visitor consent banner on mobile](screenshots/free-23-banner-mobile.png)](screenshots/free-23-banner-mobile.png) | [![Pro: Visitor consent banner on mobile](screenshots/pro-23-banner-mobile.png)](screenshots/pro-23-banner-mobile.png) |

</details>


<details>
<summary>Administrator report with synthetic visitor identifiers</summary>

| Free | Pro |
| --- | --- |
| [![Free: Administrator report with synthetic visitor identifiers](screenshots/free-24-report-administrator.png)](screenshots/free-24-report-administrator.png) | [![Pro: Administrator report with synthetic visitor identifiers](screenshots/pro-24-report-administrator.png)](screenshots/pro-24-report-administrator.png) |

</details>


<details>
<summary>Author report with visitor identifiers masked</summary>

| Free | Pro |
| --- | --- |
| [![Free: Author report with visitor identifiers masked](screenshots/free-25-report-viewer-masked.png)](screenshots/free-25-report-viewer-masked.png) | [![Pro: Author report with visitor identifiers masked](screenshots/pro-25-report-viewer-masked.png)](screenshots/pro-25-report-viewer-masked.png) |

</details>
