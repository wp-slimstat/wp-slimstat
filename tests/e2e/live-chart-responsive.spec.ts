import { test, expect } from '@playwright/test';
import { closeDb, snapshotOption, restoreOption } from './helpers/setup';
import { runWordPressFixture } from './helpers/chart';

test.afterAll(closeDb);

test('Free locked live-chart preview keeps its upgrade action inside the panel on phones', async ({ page }) => {
  await snapshotOption('active_plugins');
  try {
    runWordPressFixture("<?php deactivate_plugins('wp-slimstat-pro/wp-slimstat-pro.php', true);");
    for (const width of [320, 390, 600]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/wp-admin/admin.php?page=slimview1');
      const panel = page.locator('#slim_live_analytics .live-analytics-chart--locked');
      await expect(panel).toBeVisible();
      for (const direction of ['ltr', 'rtl']) {
        await page.evaluate(dir => { document.documentElement.dir = dir; }, direction);
        await expect(async () => {
          const bounds = (await panel.boundingBox())!;
          const action = (await panel.locator('.slimstat-upgrade-action').boundingBox())!;
          expect(bounds.height).toBeGreaterThan(100);
          expect(action.y).toBeGreaterThanOrEqual(bounds.y);
          expect(action.y + action.height).toBeLessThanOrEqual(bounds.y + bounds.height + 1);
        }).toPass();
      }
    }
  } finally { await restoreOption('active_plugins'); }
});
