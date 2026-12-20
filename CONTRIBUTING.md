# Contributing to WP Slimstat

Thanks for considering a contribution. This doc covers what's specific to
this repo — for the broader workspace (free + pro + jaan-to + tooling),
see `../CLAUDE.md` at the workspace root.

## Test pyramid

Every code change is expected to ship with the right layer of test
coverage. We organize tests in three tiers:

| Tier | Frequency | What runs | Where |
|------|-----------|-----------|-------|
| **Tier 1 · fast** | every push, every PR | PHPUnit + source-level + lint | `tests/Unit/`, `tests/*-test.php`, `php -l` |
| **Tier 2 · standard** | push or PR to `main` / `development` | Playwright E2E via wp-env | `tests/e2e/*.spec.ts` |
| **Tier 3 · nightly** | cron 02:00 UTC | Full PHP matrix + k6 perf | same files, broader matrix |

See [.github/workflows/ci.yml](.github/workflows/ci.yml) for the full
config.

## The source-level test contract

This repo's most-frequently-misunderstood pattern is the **source-level
test layer**. These are vanilla-PHP scripts (no PHPUnit dependency) that
run on every push, including on the PHP 7.4 lane where PHPUnit 10.5
cannot run.

Why this matters: the `Requires PHP: 7.4` claim in the plugin header is
only as strong as the CI lane that exercises it. Without source-level
tests, the 7.4 lane would be lint-only — and `php -l` does not verify
function existence, so a `str_contains()` call (PHP 8.0+) on PHP 7.4 ships
silently. That actually happened. See `tests/php74-no-php80-functions-test.php`.

### Three contract tests run on every push

| Script | Greps for | Enforces |
|--------|-----------|----------|
| `tests/php74-no-php80-functions-test.php` | `str_contains`, `str_starts_with`, `str_ends_with`, `fdiv`, `get_debug_type`, `preg_last_error_msg` in own code | No PHP 8.0+ stdlib calls without polyfill |
| `tests/php-implicit-nullable-test.php` | `function f(Type $x = null)` | No PHP 8.1+ E_DEPRECATED implicit-nullable signatures (fatal in PHP 9.0) |
| `tests/ci-matrix-coverage-test.php` | `Requires PHP:` header → matrix entries in ci.yml | Every supported PHP version (7.4–8.5) has at least one CI lane that runs PHPUnit or `composer test:*` (not just lint) |

Run locally:

```bash
composer test:source-level     # runs all three
composer test:php74-compat     # single test
```

### Allow-markers

Both grep tests support an allow-marker for legitimate exceptions:

```php
/* php-polyfill: ok */
echo str_contains($x, 'foo');  // intentional — polyfill bootstrap is loaded above
```

Add the marker on the comment line **immediately above** the call site.
Use sparingly — most violations should be fixed, not exempted.

### Adding a new source-level test

1. Write it as a vanilla PHP script in `tests/` (no PHPUnit dependency
   — must run on 7.4 lane).
2. Use `exit(1)` on failure, print a clear actionable error to stderr.
3. Mirror the file-walker pattern from `tests/php-implicit-nullable-test.php`
   (uses `RecursiveDirectoryIterator` + prunes `vendor-prefixed/`).
4. Register the script in `composer.json` under `scripts` as
   `test:your-name`.
5. Add it to the `test:source-level` aggregator, and `test:all` will
   pick it up automatically.

## Symmetry with wp-slimstat-pro

The pro plugin has its **own** source-level test set:

| Pro test | Equivalent in free? |
|----------|---------------------|
| `tests/ci-matrix-coverage-test.php` | yes (same shape, derives floor from pro's plugin header) |
| `tests/pro-implicit-nullable-test.php` | similar, but scans `src/` + `addons/` (pro layout) |
| `tests/vendor-deprecation-allowlist-test.php` | **no** — pro bundles `illuminate/*` + `league/container` (which free does not); free's vendor has no implicit-nullable surface |

**The intentional divergence:** when you add a source-level test to free,
**don't mechanically add it to pro** — first check whether pro has the
same exposure. Both `CONTRIBUTING.md` files document their own test set.

## Before opening a PR

1. **Run `/simplify`** on your diff (per workspace `CLAUDE.md`). This
   is mandatory before every commit.
2. **Run `php -l`** on all changed PHP files.
3. **Run `composer test:source-level`** — all three should pass.
4. **Run `composer test:unit`** on PHP 8.1+.
5. **Run the E2E suite** if you touched admin, tracker, or settings UI:
   `npm run test:e2e`.

The Tier 1 fast CI gate runs all of the above except E2E in under 3
minutes — so you don't need to do all of this locally, but doing so
saves the round-trip.

## CHANGELOG, version bumps, and release

- Every user-visible change gets a `CHANGELOG.md` entry under the next
  patch version. Prepend at the top (most recent first).
- `readme.txt` has a separate, condensed changelog block — see
  [Writing the readme.txt changelog](#writing-the-readmetxt-changelog).
- Version bump touches three places: `wp-slimstat.php` header,
  `wp-slimstat.php` `SLIMSTAT_ANALYTICS_VERSION` constant,
  `readme.txt` `Stable tag`. The
  `tests/ci-matrix-coverage-test.php` source-level test derives the PHP
  floor from the plugin header, so don't drift them.

For the full release workflow, run `/release-wp-slimstat`.

### Release banner acceptance

Before every release, review the Dashboard/Plugins announcement against the new
changelog. Keep the compact white announcement with a small blush release icon,
a version line, one benefit-led headline and up to three inline highlights with short details.
Use an outlined discovery action and a quieter Pro link; avoid cards, large buttons
and descriptive paragraphs. Target 100–150px on desktop, with natural wrapping
on smaller screens. Favor new or substantially improved features. Existing
high-value Pro features may fill unused slots; never label an existing feature
as new. Lead with features available to the current edition: Free users should
learn what they can use now, while licensed Pro users see their added detail.
Preserve accurate Free/Pro labels and prerequisites.
Update `wp_slimstat_admin::RELEASE_NOTICE_VERSION` only after reviewing the copy;
the source gate fails if it differs from the plugin version.

Verify the discovery, plans and customer destinations and their campaign parameters.
Licensed customers get discovery; inactive/locked customers get activation or
recovery. Re-run `ReleaseNoticeTest` and `release-notice.spec.ts`: successful
saved update, 14-day expiry, no timer writes on render, user/site/version dismissal,
next-version renewal, nonce/capabilities and notification preferences. Inspect
mobile, tablet, desktop and RTL views, keyboard focus and reduced motion. Archive
screenshots and exact build evidence. A release is not marketing-ready until
these checks and the advertised feature paths pass with Free and licensed Pro.

Promotion impressions, clicks and dismissals are local session aggregates and
`slimstat:promotion` events, not remote telemetry. Campaign links retain the
existing website/checkout attribution. Verify purchase attribution in the
checkout system where available; license activation alone is not a purchase.

### Writing the readme.txt changelog

The wp.org Changelog tab renders `readme.txt § == Changelog ==`. It is
read by site owners deciding whether to install or update, not by
developers.

- **Two files, two jobs.** `CHANGELOG.md` is the complete record and is
  written first. `readme.txt` is a condensed restatement of it: no
  readme claim that `CHANGELOG.md` (or git history) doesn't support. A
  fact change edits both, plus the Upgrade Notice if it is affected, in
  one commit.
- **Retention.** The readme keeps only the current major (6.x). When the
  next major ships, delete the previous major's readme entries. The last
  line always links to the full changelog:
  `**[See the full changelog for every version on GitHub](https://github.com/wp-slimstat/wp-slimstat/blob/master/CHANGELOG.md)**`.
- **Shape.** `= X.Y.Z - YYYY-MM-DD =`, an optional one-sentence bold
  lead (majors only), then the groups `**New**` → `**Improved**` →
  `**Fixed**` → `**Security**`, empty groups omitted, `*` bullets. Any
  security fix gets a `**Security**` group. Leave a blank line between
  a group label and its first bullet: without it wp.org renders the
  bullets as one paragraph with literal asterisks.
- **Writing.** One or two plain sentences per bullet on what the site
  owner gains or stops suffering. No class, function, hook, option or
  file names; no tests, CI or refactors. Link the GitHub issue when
  users reported it.
- **SEO without stuffing.** Where a change is about a feature, name it
  the way users search for it (Real-time, WooCommerce Analytics,
  Heatmaps, Goals, Funnels, UTM Campaigns, privacy), once per entry. No
  superlatives. Numbers only when measured and stated in `CHANGELOG.md`.
- **Length.** About 10 bullets at most for a patch, about 30 for a
  major.
- **Checks and publishing.** `composer test:source-level` covers the
  Upgrade Notice and the mutation patches that use readme lines as
  context. A changelog-only edit for the version already served goes
  live through `.github/workflows/wordpress-org-assets.yml` when it is
  merged to `master` — no release, tag or version change.

## Static analysis — the PHPStan baseline, disclosed

`composer phpstan` runs PHPStan at level 5 over own code (`vendor-prefixed` is excluded — it
is vendored, WP-Scoper output). Errors that predate the analysis are parked in
`phpstan-baseline.neon`, and that file is a **migration tool, not a permission**: it holds
**160 entries suppressing 311 errors**, and `tests/phpstan-baseline-ratchet-test.php` fails the
build if either number differs from `tests/PHPSTAN-BASELINE-CEILING` or if the ceiling is ever
raised. Fixing a baselined error means lowering the ceiling in the same commit; regenerating the
baseline to absorb a new error is exactly what the gate exists to refuse.

Why the disclosure lives here and not only in the config: `phpstan.neon.dist` sets
`reportUnmatchedIgnoredErrors: false` for a real reason (CI's composer autoloader differs from
the throwaway analysis one, so some entries legitimately do not recur), and the consequence is
that a fixed error leaves a dead entry behind with nothing to say so. The two numbers above are
the literal values the gate checks, so this paragraph goes stale visibly rather than silently.

## Plugin Check review

Run Plugin Check against the built ZIP and retain the unfiltered report. The `trademarked_term` finding on `wp-slimstat.php` concerns the existing `wp-slimstat` directory slug (https://wordpress.org/plugins/wp-slimstat/). Keep this installed identity and text domain so existing sites retain updates and translations. Do not rename the plugin to satisfy the new-submission slug check. Review every additional finding independently; this explanation is not a blanket exclusion.
