/**
 * AC-CNS-001/002 / AC-CON-001/002/004: WP Consent API accept/reject flows
 *
 * If WP Consent API is active, tests:
 * - Accept flow: tracking should work normally after consent granted
 * - Reject flow: no PII/tracking data written to wp_slim_stats
 *
 * Uses test.skip() when WP Consent API is not installed.
 */
import { test, expect } from '@playwright/test';
import {
  closeDb,
  snapshotSlimstatOptions,
  restoreSlimstatOptions,
  installOptionMutator,
  uninstallOptionMutator,
  setSlimstatOption,
} from './helpers/setup';
import { BASE_URL, MYSQL_CONFIG } from './helpers/env';
import * as mysql from 'mysql2/promise';

let db: mysql.Pool;
let wpConsentApiActive = false;
let cookieLawInfoActive = false;
const COOKIE_DOMAIN = new URL(BASE_URL).hostname;

test.beforeAll(async () => {
  db = mysql.createPool({ ...MYSQL_CONFIG, connectionLimit: 3 });

  // Check if WP Consent API and CookieYes (cookie-law-info) plugins are active
  const [rows] = await db.execute(
    "SELECT option_value FROM wp_options WHERE option_name = 'active_plugins'"
  ) as any;
  if (rows.length > 0) {
    const raw: string = rows[0].option_value;
    wpConsentApiActive = raw.includes('wp-consent-api');
    cookieLawInfoActive = raw.includes('cookie-law-info');
  }
});

test.afterAll(async () => {
  if (db) await db.end();
  await closeDb();
});

function isSlimstatTrackingRequest(req: import('@playwright/test').Request): boolean {
  const url = req.url();
  if (url.includes('/wp-json/slimstat/v1/hit')) return true;
  if (req.method() === 'POST' && url.includes('admin-ajax.php')) {
    const body = req.postData() || '';
    if (body.includes('action=slimtrack')) return true;
  }
  return false;
}

async function withAnonymousContext(
  page: import('@playwright/test').Page,
  url: string,
  cookies?: { name: string; value: string; domain: string; path: string }[],
): Promise<{ page: import('@playwright/test').Page; trackingRequests: string[]; cleanup: () => Promise<void> }> {
  const browser = page.context().browser()!;
  const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const newPage = await ctx.newPage();

  if (cookies) {
    await ctx.addCookies(cookies);
  }

  const trackingRequests: string[] = [];
  newPage.on('request', (req) => {
    if (isSlimstatTrackingRequest(req)) {
      trackingRequests.push(req.url());
    }
  });

  await newPage.goto(url, { waitUntil: 'domcontentloaded' });
  await newPage.waitForTimeout(3000);

  return {
    page: newPage,
    trackingRequests,
    cleanup: async () => {
      await newPage.close();
      await ctx.close();
    },
  };
}

test.describe('AC-CON-001/002: WP Consent API Accept/Reject Flows', () => {
  test.setTimeout(60_000);

  test.beforeEach(async ({ page }) => {
    test.skip(!wpConsentApiActive, 'WP Consent API plugin is not installed — skipping consent banner tests');

    await snapshotSlimstatOptions();
    installOptionMutator();

    // Configure SlimStat to use WP Consent API
    await setSlimstatOption(page, 'javascript_mode', 'on');
    await setSlimstatOption(page, 'consent_integration', 'wp_consent_api');
    await setSlimstatOption(page, 'consent_level_integration', 'statistics');
    await setSlimstatOption(page, 'gdpr_enabled', 'on');
    await setSlimstatOption(page, 'anonymous_tracking', 'off');
    await setSlimstatOption(page, 'set_tracker_cookie', 'on');
    await setSlimstatOption(page, 'ignore_capabilities', '');
  });

  test.afterEach(async () => {
    uninstallOptionMutator();
    await restoreSlimstatOptions();
  });

  test('accept flow: tracking fires after consent granted', async ({ page }) => {
    test.skip(!wpConsentApiActive, 'WP Consent API plugin is not installed — skipping accept flow test');

    const marker = `e2e-consent-accept-${Date.now()}`;
    const testUrl = `${BASE_URL}/?e2e_marker=${marker}`;

    // An active CMP owns the decision and may replace a manually seeded API cookie.
    const visitor = await withAnonymousContext(page, testUrl, cookieLawInfoActive ? undefined : [
      { name: 'wp_consent_statistics', value: 'allow', domain: COOKIE_DOMAIN, path: '/' },
    ]);

    try {
      if (cookieLawInfoActive) {
        await visitor.page.getByRole('button', { name: 'Accept All', exact: true }).click();
      }
      await expect.poll(async () => {
        const [rows] = await db.execute(
          'SELECT id FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id DESC LIMIT 1',
          [`%${marker}%`],
        ) as any;
        return rows.length;
      }, { message: 'An accepted visitor must create a stored pageview' }).toBeGreaterThan(0);
    } finally {
      await visitor.cleanup();
    }
  });

  test('reject flow: no tracking when consent denied', async ({ page }) => {
    const marker = `e2e-consent-reject-${Date.now()}`;
    const testUrl = `${BASE_URL}/?e2e_marker=${marker}`;

    // Anonymous context with deny cookie set
    const { trackingRequests, cleanup } = await withAnonymousContext(page, testUrl, [
      { name: 'wp_consent_statistics', value: 'deny', domain: COOKIE_DOMAIN, path: '/' },
    ]);

    try {
      expect(trackingRequests).toHaveLength(0);

      // Also verify no row was inserted in DB for this marker
      await new Promise((r) => setTimeout(r, 2000));
      const [rows] = await db.execute(
        'SELECT id FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id DESC LIMIT 1',
        [`%${marker}%`]
      ) as any;
      expect(rows.length).toBe(0);
    } finally {
      await cleanup();
    }
  });

  test('reject flow: no PII in wp_slim_stats after rejection', async ({ page }) => {
    const marker = `e2e-consent-pii-${Date.now()}`;
    const testUrl = `${BASE_URL}/?e2e_marker=${marker}`;

    const { cleanup } = await withAnonymousContext(page, testUrl, [
      { name: 'wp_consent_statistics', value: 'deny', domain: COOKIE_DOMAIN, path: '/' },
    ]);

    try {
      await new Promise((r) => setTimeout(r, 2000));

      // Verify no tracking data was recorded for this marker
      const [rows] = await db.execute(
        'SELECT ip, browser, username FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id DESC LIMIT 1',
        [`%${marker}%`]
      ) as any;

      // No rows should exist at all for a rejected consent visit
      expect(rows.length).toBe(0);
    } finally {
      await cleanup();
    }
  });

  test('undecided: no tracking before any consent decision', async ({ page }) => {
    const marker = `e2e-consent-undecided-${Date.now()}`;
    const testUrl = `${BASE_URL}/?e2e_marker=${marker}`;

    // No cookies at all — consent is undecided
    const { trackingRequests, cleanup } = await withAnonymousContext(page, testUrl);

    try {
      expect(trackingRequests).toHaveLength(0);
    } finally {
      await cleanup();
    }
  });

  test('consent denial persists across page navigations', async ({ page }) => {
    const browser = page.context().browser()!;
    const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    await ctx.addCookies([
      { name: 'wp_consent_statistics', value: 'deny', domain: COOKIE_DOMAIN, path: '/' },
    ]);

    const newPage = await ctx.newPage();
    const trackingRequests: string[] = [];
    newPage.on('request', (req) => {
      if (isSlimstatTrackingRequest(req)) trackingRequests.push(req.url());
    });

    // Navigate across multiple pages
    for (const slug of ['', 'sample-page', '?p=1']) {
      await newPage.goto(`${BASE_URL}/${slug}`, { waitUntil: 'domcontentloaded' });
      await newPage.waitForTimeout(2000);
    }

    expect(trackingRequests).toHaveLength(0);

    await newPage.close();
    await ctx.close();
  });
});

// ─── AC-CNS-004: CookieYes (cookie-law-info) consent flows ────────────────────

test.describe('AC-CNS-004: CookieYes (cookie-law-info) Accept/Reject Flows', () => {
  test.setTimeout(60_000);

  test.beforeEach(async ({ page }) => {
    test.skip(!cookieLawInfoActive || !wpConsentApiActive, 'CookieYes and WP Consent API are required for this integration');

    await snapshotSlimstatOptions();
    installOptionMutator();

    // CookieYes integrates through the supported WP Consent API setting.
    // A consent change on the current page requires the client-side tracker.
    await setSlimstatOption(page, 'javascript_mode', 'on');
    await setSlimstatOption(page, 'consent_integration', 'wp_consent_api');
    await setSlimstatOption(page, 'consent_level_integration', 'statistics');
    await setSlimstatOption(page, 'gdpr_enabled', 'on');
    await setSlimstatOption(page, 'anonymous_tracking', 'off');
    await setSlimstatOption(page, 'set_tracker_cookie', 'on');
    await setSlimstatOption(page, 'ignore_capabilities', '');
  });

  test.afterEach(async () => {
    uninstallOptionMutator();
    await restoreSlimstatOptions();
  });

  test('CookieYes: accepting analytics through the banner records a pageview', async ({ page }) => {
    const marker = `cli-accept-${Date.now()}`;
    const ctx = await withAnonymousContext(page, `${BASE_URL}/?e2e_marker=${marker}`);
    try {
      expect(ctx.trackingRequests).toHaveLength(0);
      await ctx.page.getByRole('button', { name: 'Accept All', exact: true }).click();
      await expect.poll(async () => {
        const [rows] = await db.execute('SELECT COUNT(*) AS n FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]) as any;
        return Number(rows[0].n);
      }).toBe(1);
    } finally { await ctx.cleanup(); }
  });

  test('an active consent provider warns administrators when SlimStat consent checks are off (#465)', async ({ page }) => {
    await setSlimstatOption(page, 'gdpr_enabled', 'off');
    await setSlimstatOption(page, 'is_tracking', 'on');
    await setSlimstatOption(page, 'privacy_review_notice', 'no');
    const [meta]: any = await db.execute("SELECT umeta_id, meta_value FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1_privacy-review'");
    await db.execute("DELETE FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1_privacy-review'");
    const [before]: any = await db.execute("SELECT option_value FROM wp_options WHERE option_name='slimstat_options'");
    const notice = page.locator('[data-notice-key="privacy-review"]');
    try {
      await page.goto(`${BASE_URL}/wp-admin/index.php`);
      await expect(notice).toContainText('records visits without checking consent');
      await expect(notice.getByRole('link', { name: 'Review privacy settings' })).toHaveAttribute('href', /page=slimconfig&tab=9$/);
      await notice.getByRole('button', { name: 'Dismiss this notice.' }).click();
      await expect(notice).toHaveCount(0);
      await page.reload();
      await expect(notice).toHaveCount(0);
      const [after]: any = await db.execute("SELECT option_value FROM wp_options WHERE option_name='slimstat_options'");
      expect(after[0].option_value).toBe(before[0].option_value);
      await db.execute("DELETE FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1_privacy-review'");
      await setSlimstatOption(page, 'gdpr_enabled', 'on');
      await page.reload();
      await expect(notice).toHaveCount(0);
    } finally {
      await db.execute("DELETE FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1_privacy-review'");
      if (meta.length) await db.execute("INSERT INTO wp_usermeta (umeta_id, user_id, meta_key, meta_value) VALUES (?, 1, 'slimstat_notice_dismissals_1_privacy-review', ?)", [meta[0].umeta_id, meta[0].meta_value]);
    }
  });

  test('CookieYes: rejecting analytics blocks tracking and database writes', async ({ page }) => {
    const marker = `cli-reject-${Date.now()}`;
    const ctx = await withAnonymousContext(page, `${BASE_URL}/?e2e_marker=${marker}`);
    try {
      await ctx.page.getByRole('button', { name: 'Reject All', exact: true }).click();
      await ctx.page.waitForTimeout(2000);
      expect(ctx.trackingRequests).toHaveLength(0);
      const [rows] = await db.execute('SELECT COUNT(*) AS n FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]) as any;
      expect(Number(rows[0].n)).toBe(0);
    } finally { await ctx.cleanup(); }
  });

  test('CookieYes: no decision defaults to no tracking', async ({ page }) => {
    const marker = `cli-nodecision-${Date.now()}`;
    const ctx = await withAnonymousContext(page, `${BASE_URL}/?e2e_marker=${marker}`);
    try {
      expect(ctx.trackingRequests).toHaveLength(0);
      const [rows] = await db.execute('SELECT COUNT(*) AS n FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]) as any;
      expect(Number(rows[0].n)).toBe(0);
    } finally { await ctx.cleanup(); }
  });

  test('CookieYes: reject persists across page navigation', async ({ page }) => {
    const marker = `cli-persist-${Date.now()}`;
    const ctx = await withAnonymousContext(page, `${BASE_URL}/?e2e_marker=${marker}`);
    try {
      await ctx.page.getByRole('button', { name: 'Reject All', exact: true }).click();
      await expect.poll(async () => (await ctx.page.context().cookies()).find(cookie => cookie.name === 'wp_consent_statistics')?.value).toBe('deny');
      await ctx.page.goto(`${BASE_URL}/?p=1&e2e_marker=${marker}`, { waitUntil: 'domcontentloaded' });
      await ctx.page.waitForTimeout(2000);
      expect(ctx.trackingRequests).toHaveLength(0);
      const [rows] = await db.execute('SELECT COUNT(*) AS n FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]) as any;
      expect(Number(rows[0].n)).toBe(0);
    } finally { await ctx.cleanup(); }
  });
});
