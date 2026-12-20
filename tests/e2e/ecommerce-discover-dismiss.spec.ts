/** Secondary reports load on demand and remain usable after refresh. */
import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { runWordPressFixture } from './helpers/chart';
import { requireProBooted } from './helpers/pro-state';
import { closeDb } from './helpers/setup';
const source = readFileSync(new URL('./helpers/ecommerce-data.php', import.meta.url), 'utf8').replace(/^<\?php\s*/, '');
const fixture = (mode: string) => JSON.parse(runWordPressFixture(`<?php\n$fixture_mode = '${mode}';\n${source}`));

test('More reports loads secondary dimensions and preserves the selected tab @woocommerce', async ({ page }) => {
  await requireProBooted(page);
  fixture('cleanup');
  try {
    const seed = fixture('seed');
    const day = new Date(seed.start * 1000).toISOString().slice(0, 10);
    await page.goto('/wp-admin/admin.php?' + new URLSearchParams({ page: 'slimview7', type: 'custom', from: day, to: day }));
    const dashboard = page.locator('[data-ecommerce]');
    await expect(dashboard.locator('[data-metric=net]')).toBeVisible();
    await expect(dashboard.getByRole('tabpanel', { name: 'Coupons', exact: true })).not.toBeVisible();
    await dashboard.locator('.ss-ec-more > summary').click();
    const coupons = dashboard.getByRole('tabpanel', { name: 'Coupons', exact: true });
    await expect(coupons).toBeVisible();
    await expect(coupons).toContainText('fixture-spring');
    await dashboard.getByRole('tab', { name: 'Customer segments', exact: true }).click();
    await dashboard.getByRole('link', { name: 'Refresh Ecommerce reports' }).click();
    await expect(dashboard.getByRole('tabpanel', { name: 'Customer segments', exact: true })).toBeVisible();
    await expect(coupons).toBeVisible();
    await expect(coupons).toContainText('fixture-spring');
    for (const view of ['customer', 'coupon', 'journey']) {
      await expect(dashboard.locator(`[data-ec-view="${view}"] .slimstat-ai-prompt`)).toBeVisible();
    }
    await expect(dashboard.getByRole('link', { name: 'Check your update license' })).toHaveCount(0);
  } finally { fixture('cleanup'); await closeDb(); }
});
