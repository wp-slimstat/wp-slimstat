# Consent & GDPR

Consent & GDPR controls whether SlimStat stores anonymous or PII-bearing analytics data, integrates with the WP Consent API / CMP banners, and renders SlimStat's built-in GDPR banner without breaking page caching.

## Sub-features

- `consent-anonymous-default` tracks anonymously (or withholds PII) when consent is denied or not yet granted.
- `consent-banner-render` renders SlimStat's built-in GDPR banner when `gdpr_enabled` and `use_slimstat_banner` are `on`.
- `consent-upgrade-js` upgrades an in-flight anonymous session to PII once consent is granted, without duplicating pageviews.
- `consent-wp-api` honors WP Consent API `statistics` category denial and grants.

## How to get to it (user POV)

- Configure consent under **SlimStat → Settings → Tracker → Privacy & GDPR** (`admin.php?page=slimconfig&tab=2`).
- Load any public frontend page as a visitor with no consent cookie, accept or decline the banner, and observe cookies and tracking requests.

## Driving it with bin/drive.mjs

Preconditions:

- `node bin/drive.mjs doctor --site <slug>` passes.
- Save options first: `node bin/drive.mjs state save before --site <slug>`.

- **Verify JS consent state machine (L1).** Run `node tests/consent-decision.cjs && node tests/woocommerce-consent.cjs`. Expect all assertions to print `PASS`.
- **Inspect frontend consent config (L3).** Run `node bin/drive.mjs page / --show params --site <slug>`. Expect `status: 200`, `cacheSafe: true`, and `slimstatParams` present with the site's expected consent/GDPR flags.
- **Verify built-in banner UI when enabled (L4).** After enabling `gdpr_enabled=on` and `use_slimstat_banner=on` on a disposable site, run `node bin/drive.mjs browser / --wait-selector ".slimstat-gdpr-banner" --screenshot gdpr-banner --site <slug>`. Expect `ok: true`, `consoleErrors: []`, and banner visible in screenshot; then run `node bin/drive.mjs state restore before --site <slug>`.

## Gotchas

- Never leave `gdpr_enabled` toggled on a shared devsite — always restore via `state restore before` and confirm `verified: true`.
- Full WP Consent API / CookieYes / WooCommerce multi-plugin flows require those plugins active (tested in CI Tier 2 / Playwright `@compat` and `@woocommerce`).
