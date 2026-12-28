# Cookie Rocks compatibility checks

Run only against a disposable WordPress database with the existing E2E harness
environment configured. Install the actual Cookie Rocks Audit and WP Consent API
packages first. The lane fails if either is missing; it does not add conditional
skips to the normal browser suite. Audit 2.15.2 needs WordPress 6.5 or later.

```sh
npx playwright test --config=tests/compat/cookie-rocks/playwright.config.ts
```

The tests execute Audit's real scan buffer with client and server tracking,
check that scanning preserves consent and saved settings, and verify that GPC
overrides an allowed statistics category. Audit is not a consent banner. Its
results do not verify the separate Cookie Rocks Pro banner. Test the latter's
actual accept/refuse controls when that package is available; calling the WP
Consent API directly is not a substitute for testing its banner.
