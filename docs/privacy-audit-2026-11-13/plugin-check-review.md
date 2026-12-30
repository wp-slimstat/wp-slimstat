# Plugin Check follow-up: 18 December 2026

This review covers the remaining findings from the privacy candidate, including the commercial Pro companion. Raw Plugin Check output remains part of the local qualification evidence; no check is disabled or hidden.

## Fixed

- The Free readme exceeded the parser's combined Description/Other Notes limit. Condensed the feature lists while retaining the privacy, external-service, retention and upgrade disclosures. The parser applies a word limit even though its warning says characters.
- The toolbar refresh script had no loading strategy. It now requests `defer` through the WordPress script API, preserving the footer fallback on older core. A browser regression reproduced the missing attribute before the change and verifies execution afterward.
- The existing toolbar test found that the Heatmap icon did not follow the active admin colour scheme on hover. Explicit hover/focus inheritance fixes that state without changing the resting brand colour.

## Findings retained with a reviewed disposition

- `trademarked_term`, Free and Pro: the scanner objects to `wp` in the established plugin directory names. Renaming those directories changes installed plugin identity, update matching and integrations. This privacy update preserves the existing slugs. This is not a new-slug approval or a claim that the scanner returned zero warnings.
- `EnqueuedStylesScope` and `EnqueuedScriptsScope`, Free: the toolbar is intentionally available across frontend pages to authorized report viewers. The scope scanner visits page types as an authorized user; it does not establish that anonymous visitors receive these assets. Runtime checks cover anonymous visitors, subscribers without report permission, a hidden toolbar and an authorized visible toolbar. Only the last case enqueues the stylesheet/script. Removing frontend assets would break the toolbar.
- `plugin_updater_detected` (error) and two `update_modification_detected` warnings, Pro: Nexus delivers the separately distributed commercial plugin's updates. The scanner applies WordPress.org-hosted-plugin distribution rules. Pro is not the WordPress.org artifact; removing its updater would remove customers' update delivery. These remain raw findings, not a clean Plugin Check pass. Free must not acquire this updater.

WordPress documents [script metadata](https://developer.wordpress.org/reference/functions/wp_script_add_data/) and [directory distribution rules](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/). No hosting or directory approval is inferred from local tests.

## Free-to-Pro review

Privacy, consent, IP protection, retention and personal-data requests remain available in Free. The privacy setup has no new purchase action. The existing Pro settings and License entry points explain practical outcomes: visual heatmaps, funnel drop-off and scheduled reports, with the existing activation path for customers who already own Pro. The readme explains when Free is enough and when Pro adds value, including the additional data flows of optional Pro services.

No urgency, compliance upsell, new telemetry or automatic feature enablement was added. This is a clarity improvement, not a measured conversion-rate claim; no sales experiment was run.
