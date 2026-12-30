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

// Needs no Pro, so GitHub's WooCommerce lane runs it with real orders.
test('Countries, customer types and categories load once, when More reports opens @woocommerce', async ({ page }) => {
  fixture('cleanup');
  try {
    const seed = fixture('seed');
    const day = new Date(seed.start * 1000).toISOString().slice(0, 10);
    const loads: URLSearchParams[] = [];
    page.on('request', request => {
      const body = new URLSearchParams(request.postData() ?? '');
      if (request.method() === 'POST' && body.get('action') === 'slimstat_load_report' && body.get('report_id') === 'slim_p10_01') loads.push(body);
    });
    const query = { page: 'slimview7', type: 'custom', from: day, to: day, 'fs[addon_ecommerce_currency]': 'equals USD' };
    const dashboard = page.locator('[data-ecommerce]');
    const more = dashboard.locator('#ss-ec-more > summary');
    const late = ['country', 'returning', 'category'].map(name => dashboard.locator(`#ss-ec-panel-${name}`));

    await page.goto('/wp-admin/admin.php?' + new URLSearchParams(query));
    await expect(dashboard.locator('[data-metric=net]')).toContainText('115');
    await expect(dashboard.locator('#ss-ec-panel-product .ss-ec-rankings li').first()).toBeVisible();
    for (const list of late) {
      await expect(list).toBeHidden();
      await expect(list.locator('[data-pending]')).toHaveCount(1);
      await expect(list.locator('.ss-ec-rankings')).toHaveCount(0);
    }
    const before = loads.length;

    // Opened from the keyboard: the lists arrive, focus stays, dates and filters stay.
    await more.focus();
    await page.keyboard.press('Enter');
    for (const list of late) {
      await expect(list.locator('.ss-ec-rankings li').first()).toBeVisible();
      await expect(list.locator('[data-pending]')).toHaveCount(0);
    }
    await expect(more).toBeFocused();
    await expect(dashboard.locator('[data-metric=net]')).toContainText('115');
    expect(loads.length).toBe(before + 1);
    expect(loads[before].get('ecommerce_more')).toBe('1');
    expect(loads[before].get('fs[addon_ecommerce_currency]')).toBe('equals USD');

    // Closing and opening again shows what is already there.
    await more.click();
    await expect(late[0]).toBeHidden();
    await more.click();
    await expect(late[0].locator('.ss-ec-rankings li').first()).toBeVisible();
    await page.waitForTimeout(500);
    expect(loads.length).toBe(before + 1);

    // A filter that needs one of these lists loads it without opening More reports first.
    await page.goto('/wp-admin/admin.php?' + new URLSearchParams(query));
    await expect(late[0].locator('[data-pending]')).toHaveCount(1);
    await page.evaluate(() => {
      (window as any).choices = null;
      (window as any).SlimStatEcommerce.filterOptions('addon_ecommerce_category', (options: unknown[]) => { (window as any).choices = options; });
    });
    await expect.poll(() => page.evaluate(() => (window as any).choices?.map((option: { label: string }) => option.label))).toEqual(['Uncategorized']);

    // A failed load says so and Refresh recovers.
    await page.goto('/wp-admin/admin.php?' + new URLSearchParams(query));
    await expect(late[0].locator('[data-pending]')).toHaveCount(1);
    await page.route('**/admin-ajax.php', route => (route.request().postData() ?? '').includes('ecommerce_more=1') ? route.abort() : route.continue());
    await more.click();
    await expect(late[0].locator('[data-pending]')).toHaveText('This report could not load. Refresh to retry.');
    await page.unroute('**/admin-ajax.php');
    await dashboard.getByRole('link', { name: 'Refresh Ecommerce reports' }).click();
    await expect(late[0].locator('.ss-ec-rankings li').first()).toBeVisible();
  } finally { fixture('cleanup'); await closeDb(); }
});
