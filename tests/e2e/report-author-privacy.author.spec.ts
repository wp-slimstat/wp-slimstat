import { test, expect } from '@playwright/test';
import {
  clearStatsTable,
  closeDb,
  getPool,
  restoreAllOptions,
  restoreSlimstatOptions,
  setSlimstatSetting,
  setSlimstatOptions,
  snapshotOption,
  snapshotSlimstatOptions,
} from './helpers/setup';
import { AUTHOR_USER, BASE_URL } from './helpers/env';
import { getProState, requireProBooted } from './helpers/pro-state';

let wpNow = 0;

async function chartNonce(page: import('@playwright/test').Page): Promise<string> {
  await page.goto(`${BASE_URL}/wp-admin/admin.php?page=slimview2`, { waitUntil: 'domcontentloaded' });
  const value = await page.evaluate(() => (window as any).slimstat_chart_vars?.nonce);
  expect(typeof value).toBe('string');
  return value;
}

async function liveNonce(page: import('@playwright/test').Page): Promise<string> {
  const value = await page.evaluate(() => (window as any).wp_slimstat_ajax?.nonce);
  expect(typeof value).toBe('string');
  return value;
}

async function adminbarNonce(page: import('@playwright/test').Page): Promise<string> {
  await page.goto(BASE_URL, { waitUntil: 'domcontentloaded' });
  const value = await page.evaluate(() => (window as any).SlimStatAdminBar?.security);
  expect(typeof value).toBe('string');
  return value;
}

async function pinWpClockAwayFromMidnight(): Promise<number> {
  const [rows] = await getPool().execute('SELECT UNIX_TIMESTAMP() AS now, HOUR(UTC_TIMESTAMP()) AS hour') as any;
  const offset = 12 - Number(rows[0].hour);
  await getPool().execute("UPDATE wp_options SET option_value = '' WHERE option_name = 'timezone_string'");
  await getPool().execute("UPDATE wp_options SET option_value = ? WHERE option_name = 'gmt_offset'", [String(offset)]);
  return Number(rows[0].now) + offset * 3600;
}

async function seedAuthorRows(now: number): Promise<void> {
  now -= 120;
  await getPool().execute(
    `INSERT INTO wp_slim_stats
       (resource, country, dt, dt_out, ip, visit_id, browser, platform, content_type, author)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
    [
      '/author-own', 'de', now, now, '127.0.0.1', 101, 'Chrome', 'Windows', 'post', AUTHOR_USER,
      '/author-secret-a', 'us', now, now, '127.0.0.2', 201, 'Chrome', 'Windows', 'post', 'another-author',
      '/author-secret-b', 'gb', now, now, '127.0.0.3', 202, 'Chrome', 'Windows', 'post', 'another-author',
    ],
  );
  await getPool().execute(
    "DELETE FROM wp_options WHERE option_name LIKE '\\_transient\\_slimstat\\_%' OR option_name LIKE '\\_transient\\_timeout\\_slimstat\\_%'",
  );
}

test.describe('author report privacy boundaries', () => {
  test.beforeEach(async () => {
    await snapshotSlimstatOptions();
    await snapshotOption('timezone_string');
    await snapshotOption('gmt_offset');
    wpNow = await pinWpClockAwayFromMidnight();
    await clearStatsTable();
    await setSlimstatSetting('restrict_authors_view', 'on');
    await setSlimstatSetting('can_view', '');
  });

  test.afterEach(async () => {
    await restoreSlimstatOptions();
    await restoreAllOptions();
    await clearStatsTable();
  });

  test.afterAll(async () => { await closeDb(); });

  test('personal-data masking preserves author counts and removes visitor identity from report HTML and CSV', async ({ page }) => {
    await seedAuthorRows(wpNow);
    await setSlimstatSetting('capability_can_view', 'read');
    await setSlimstatOptions({ mask_personal_data: 'on' });
    await getPool().execute("UPDATE wp_slim_stats SET ip='198.51.100.73', username='private-visitor', email='private@example.test', notes='private-note' WHERE resource='/author-own'");
    await page.goto(`${BASE_URL}/wp-admin/admin.php?page=slimview1`, { waitUntil: 'domcontentloaded' });
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report).toContainText('/author-own');
    const html = await report.innerHTML();
    for (const value of ['198.51.100.73', 'private-visitor', 'private@example.test', 'private-note', '/author-secret']) {
      expect(html).not.toContain(value);
    }
    await expect(report).toContainText('Hidden');
    await expect(report.locator('a.whois')).toHaveCount(0);
    await expect(report.locator('img[src*="gravatar"]')).toHaveCount(0);
    // Free CI has no CSV add-on. Keep its HTML and exact-count assertions,
    // and require the complete export journey whenever Pro is installed.
    if ((await getProState(page)).pro_installed) {
      await requireProBooted(page);
      const exportUrl = await report.locator('.button-export-to-xls').getAttribute('href');
      expect(exportUrl).toBeTruthy();
      const exported = await page.request.get(exportUrl!);
      expect(exported.ok()).toBe(true);
      expect(exported.headers()['content-type']).toContain('text/csv');
      const csv = await exported.text();
      expect(csv).toContain('/author-own');
      for (const value of ['198.51.100.73', 'private-visitor', 'private@example.test', 'private-note', '/author-secret']) {
        expect(csv).not.toContain(value);
      }
    } else {
      await expect(report.locator('.button-export-to-xls')).toHaveCount(0);
    }

    // Author scope still exposes precisely the one owned pageview, even with masking enabled.
    const nonce = await chartNonce(page);
    const response = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, { form: {
      action: 'slimstat_fetch_chart_data', nonce, granularity: 'hourly',
      args: JSON.stringify({ start: wpNow - 3600, end: wpNow + 1, chart_data: { data1: 'COUNT(id)', data2: 'COUNT(DISTINCT ip)' } }),
    }});
    const chart = await response.json();
    expect(chart.success).toBe(true);
    expect(chart.data.data.datasets.v1.reduce((sum: number, value: number) => sum + value, 0)).toBe(1);
  });


  test('configured capability denies a valid author chart nonce', async ({ page }) => {
    await setSlimstatSetting('capability_can_view', 'read');
    const validNonce = await chartNonce(page);
    await setSlimstatSetting('capability_can_view', 'manage_options');
    const response = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, {
      form: {
        action: 'slimstat_fetch_chart_data',
        nonce: validNonce,
        granularity: 'hourly',
        args: JSON.stringify({ start: wpNow - 3600, end: wpNow, chart_data: { data1: 'COUNT(id)', data2: 'COUNT(DISTINCT ip)' } }),
      },
    });
    expect(await response.json()).toMatchObject({ success: false, data: { message: 'Insufficient permissions' } });
  });

  test('forged chart filters, admin bar, and autosuggest remain in the author scope', async ({ page }) => {
    // :is_pro below is a Pro assertion. Gate it on Pro having actually BOOTED, so an
    // active-but-dead Pro fails here by name instead of arriving as an opaque
    // `expect(is_pro).toBe(true)` mismatch attributed to author scoping.
    await requireProBooted(page);
    await setSlimstatSetting('capability_can_view', 'read');
    await seedAuthorRows(wpNow);
    const validChartNonce = await chartNonce(page);
    const validLiveNonce = await liveNonce(page);
    const chartResponse = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, {
      form: {
        action: 'slimstat_fetch_chart_data',
        nonce: validChartNonce,
        granularity: 'hourly',
        args: JSON.stringify({
          start: wpNow - 3600,
          end: wpNow + 1,
          filters: { author: ['equals', 'another-author'] },
          chart_data: { data1: 'COUNT(id)', data2: 'COUNT(DISTINCT ip)' },
        }),
      },
    });
    const chart = await chartResponse.json();
    expect(chart.success).toBe(true);
    expect(chart.data.data.datasets.v1.reduce((sum: number, value: number) => sum + value, 0)).toBe(1);

    const security = await adminbarNonce(page);
    const resources = async () => {
      const response = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, {
        form: { action: 'slimstat_get_filter_options', security, dimension: 'resource' },
      });
      return response.json();
    };
    // Fresh installs mask URLs. Verify that boundary and the author scope independently.
    await setSlimstatOptions({ mask_personal_data: 'on' });
    expect(await resources()).toEqual({ success: true, data: [] });
    await setSlimstatOptions({ mask_personal_data: 'off' });
    expect(await resources()).toEqual({ success: true, data: ['/author-own'] });

    const adminbarResponse = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, {
      form: { action: 'slimstat_get_adminbar_stats', security },
    });
    const adminbar = await adminbarResponse.json();
    expect(adminbar.success).toBe(true);
    expect(adminbar.data.online.count).toBe(1);
    expect(adminbar.data.sessions.count).toBe(1);
    expect(adminbar.data.is_pro).toBe(true);
    expect(Math.max(...adminbar.data.chart.data)).toBe(1);

    for (const metric of ['users', 'pages', 'countries']) {
      const response = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, {
        form: {
          action: 'slimstat_get_live_analytics_data',
          nonce: validLiveNonce,
          report_id: 'slim_live_analytics',
          metric,
        },
      });
      const live = await response.json();
      expect(live.success).toBe(true);
      expect(live.data.users_live).toBe(1);
      expect(live.data.pages_live).toBe(1);
      expect(live.data.countries_live).toBe(1);
      expect(Math.max(...live.data.active_users_per_minute.data)).toBe(1);
    }
  });
});
