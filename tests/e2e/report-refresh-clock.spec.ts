/** Issue #450: refresh controls with third-party date filters. GPL-2.0-or-later. */
import { test, expect } from '@playwright/test';
import {
  clearStatsTable, closeDb, seedPageviews, setOptionValue, snapshotOption,
  restoreAllOptions, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOption,
} from './helpers/setup';

test.describe('Report refresh clock @compat', () => {
  test.use({ viewport: { width: 1280, height: 480 } });
  test.beforeEach(async ({ page }) => {
    for (const key of ['timezone_string', 'gmt_offset', 'slimstat_test_date_clock', 'WPLANG']) {
      await snapshotOption(key);
    }
    await snapshotSlimstatOptions();
    await setOptionValue('timezone_string', '');
    await setOptionValue('gmt_offset', '-5');
    await setOptionValue('slimstat_test_date_clock', 'utc');
    await setSlimstatOption(page, 'refresh_interval', '3');
    await clearStatsTable();
  });

  test.afterEach(async () => {
    await restoreSlimstatOptions();
    await restoreAllOptions();
    await closeDb();
  });

  for (const [offset, mode] of [[-5, 'utc'], [5.75, 'utc'], [0, 'ahead'], [0, '']] as const) {
    test(`live controls and manual AJAX refresh: UTC${offset}, ${mode || 'unfiltered'}`, async ({ page }) => {
      await setOptionValue('gmt_offset', String(offset));
      await setOptionValue('slimstat_test_date_clock', mode);
      await setSlimstatOption(page, 'refresh_interval', '0');
      const now = Math.floor(Date.now() / 1000) + offset * 3600;
      await seedPageviews({ count: 1, resourcePrefix: '/clock-before-', baseDt: now });
      await page.goto('/wp-admin/admin.php?page=slimview1');
      const report = page.locator('#slim_p7_02');
      await report.scrollIntoViewIfNeeded();
      await expect(report).toContainText('/clock-before-');
      const refresh = report.locator('a.noslimstat.refresh');
      await expect(refresh).toBeVisible();
      await expect(refresh).toHaveAttribute('title', /\S/);
      await expect(report.locator('.refresh-countdown')).toHaveCount(0);
      await seedPageviews({ count: 1, resourcePrefix: '/clock-manual-', baseDt: now });
      const response = page.waitForResponse(r => r.url().includes('admin-ajax.php') &&
        (r.request().postData() || '').includes('slimstat_load_report') &&
        (r.request().postData() || '').includes('slim_p7_02'));
      await refresh.click();
      expect((await response).ok()).toBe(true);
      await expect(report).toContainText('/clock-manual-');
      await expect(report.locator('.refresh-countdown')).toHaveCount(0);
    });
  }

  test('countdown actually refreshes new rows without a click', async ({ page }) => {
    const now = Math.floor(Date.now() / 1000) - 5 * 3600;
    await seedPageviews({ count: 1, resourcePrefix: '/clock-start-', baseDt: now });
    await page.goto('/wp-admin/admin.php?page=slimview1');
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report).toContainText('/clock-start-');
    await expect(report.locator('.refresh-countdown')).toBeVisible();
    await expect(report.locator('.refresh-timer')).toHaveText(/\d+/);
    await seedPageviews({ count: 1, resourcePrefix: '/clock-automatic-', baseDt: now });
    await page.mouse.move(0, 0);
    await expect(report).toContainText('/clock-automatic-', { timeout: 15_000 });
  });

  test('disabled auto-refresh preserves the manual refresh button', async ({ page }) => {
    await setSlimstatOption(page, 'refresh_interval', '0');
    await page.goto('/wp-admin/admin.php?page=slimview1');
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report.locator('a.noslimstat.refresh')).toBeVisible();
    await expect(report.locator('.refresh-countdown')).toHaveCount(0);
  });

  test('historical range stays historical when a calendar moves the clock backwards', async ({ page }) => {
    await setOptionValue('gmt_offset', '0');
    await setOptionValue('slimstat_test_date_clock', 'behind');
    // Two days ago stays outside the five-minute grace window even just after midnight.
    const historical = Math.floor(Date.now() / 1000) - 2 * 86400;
    const date = new Date(historical * 1000).toISOString().slice(0, 10);
    await seedPageviews({ count: 1, resourcePrefix: '/clock-historical-', baseDt: historical });
    await page.goto(`/wp-admin/admin.php?page=slimview1&type=custom&from=${date}&to=${date}`);
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report).toContainText('/clock-historical-');
    await expect(report.locator('a.noslimstat.refresh')).toHaveCount(0);
    await expect(report.locator('.refresh-countdown')).toHaveCount(0);
  });

  test('Persian refresh labels remain translated with the timestamp filter active', async ({ page }) => {
    await setOptionValue('WPLANG', 'fa_IR');
    await seedPageviews({ count: 1, baseDt: Math.floor(Date.now() / 1000) - 5 * 3600 });
    await page.goto('/wp-admin/admin.php?page=slimview1');
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report.locator('a.noslimstat.refresh')).toHaveAttribute('title', 'تازه سازی');
    await expect(report.locator('.refresh-countdown')).toContainText('تازه سازی در');
  });
});
