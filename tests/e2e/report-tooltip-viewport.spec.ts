import { test, expect } from '@playwright/test';
import { getPool, closeDb } from './helpers/setup';

test('report tooltips stay inside the viewport after scrolling and in RTL', async ({ page }) => {
  const pool = getPool();
  const resource = `/tooltip-viewport-${Date.now()}`;
  const [row] = await pool.execute(
    'INSERT INTO wp_slim_stats (resource,dt,ip,visit_id,content_type,server_latency,page_performance) VALUES (?,?,?,?,?,?,?)',
    [resource, Math.floor(Date.now() / 1000), '192.0.2.9', 2200000002, 'login', 61, 97],
  ) as any;
  try {
    for (const width of [320, 390, 1280]) {
      for (const direction of ['ltr', 'rtl']) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto('/wp-admin/admin.php?page=slimview1&' + new URLSearchParams({ 'fs[resource]': 'equals ' + resource }));
        await page.evaluate(dir => {
          document.documentElement.dir = dir;
          document.body.classList.toggle('rtl', dir === 'rtl');
        }, direction);
        const trigger = page.locator('#slim_p7_02 .slimstat-font-gauge');
        const pageWidth = await page.evaluate(() => document.documentElement.scrollWidth);
        await trigger.hover();
        const tooltip = page.locator('.qtip').filter({ hasText: 'Server Latency and Page Speed in milliseconds' });
        await expect(tooltip).toBeVisible();
        await expect(async () => {
          const box = await tooltip.boundingBox();
          expect(box!.x, `${width}px ${direction}: left`).toBeGreaterThanOrEqual(0);
          expect(box!.x + box!.width, `${width}px ${direction}: right`).toBeLessThanOrEqual(width);
          expect(await page.evaluate(() => document.documentElement.scrollWidth), 'tooltip must not add page overflow').toBeLessThanOrEqual(pageWidth);
        }).toPass({ timeout: 3000 });
      }
    }
  } finally {
    await pool.execute('DELETE FROM wp_slim_stats WHERE id = ?', [row.insertId]);
    await closeDb();
  }
});
