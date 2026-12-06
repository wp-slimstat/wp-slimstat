import { test, expect } from '@playwright/test';
import { ADMIN_USER } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, getPool, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption } from './helpers/setup';
import type { ResultSetHeader } from 'mysql2';

test.use({ viewport: { width: 1600, height: 900 } });

const marker = `resource-filters-${Date.now()}`;
const resources = ['/wordpress/?page_id=3401', '/wordpress/?page_id=3402&preview=true', '/caf%c3%a9/?p=3403', '/a+b/100%/?p=3404'];
let savedLayout: string;
const ids: number[] = [];

test.beforeAll(async () => {
  await snapshotSlimstatOptions();
  await snapshotOption('slimstat_filters');
  await setSlimstatOptions({ async_load: 'no', refresh_interval: '0', convert_resource_urls_to_titles: 'no' });
  savedLayout = runWordPressFixture(`<?php
$user = get_user_by('login', '${ADMIN_USER}');
$key = 'meta-box-order_slimstat_page_slimlayout';
echo wp_json_encode(['exists' => metadata_exists('user', $user->ID, $key), 'value' => get_user_meta($user->ID, $key, true)]);
update_user_meta($user->ID, $key, ['slimview1' => 'slim_p7_02']);
`);
  for (const [i, resource] of resources.entries()) {
    const [result] = await getPool().execute<ResultSetHeader>(
      'INSERT INTO wp_slim_stats (resource, dt, visit_id, ip, browser, platform, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?)',
      [resource, Math.floor(Date.now() / 1000) - i, 452000 + i, '192.0.2.45', 'Firefox', 'linux', marker],
    );
    ids.push(result.insertId);
  }
});

test.afterAll(async () => {
  await getPool().execute('DELETE FROM wp_slim_stats WHERE user_agent = ?', [marker]);
  if (savedLayout) runWordPressFixture(`<?php
$user = get_user_by('login', '${ADMIN_USER}');
$saved = json_decode(base64_decode('${Buffer.from(savedLayout).toString('base64')}'), true);
$key = 'meta-box-order_slimstat_page_slimlayout';
if ($saved['exists']) { update_user_meta($user->ID, $key, $saved['value']); }
else { delete_user_meta($user->ID, $key); }
`);
  await restoreSlimstatOptions();
  await restoreOption('slimstat_filters');
  await closeDb();
});

function reportUrl(resource?: string): string {
  const params = new URLSearchParams({ page: 'slimview1', 'fs[user_agent]': `equals ${marker}` });
  if (resource !== undefined) params.set('fs[resource]', `equals ${resource}`);
  return `/wp-admin/admin.php?${params}`;
}

for (const [i, resource] of resources.entries()) {
  test(`@compat direct resource filter preserves ${resource} (#452)`, async ({ page }) => {
    await page.goto(reportUrl(resource));
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report.locator(`[data-pageview-id="${ids[i]}"]`)).toHaveCount(1);
    await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
  });

  test(`@compat clicked resource filter preserves ${resource} (#452)`, async ({ page }) => {
    await page.goto(reportUrl());
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report.locator('[data-pageview-id]')).toHaveCount(resources.length);
    const links = report.locator('a.slimstat-filter-link[href*="fs%5Bresource%5D"]');
    const hrefs = await links.evaluateAll(elements => elements.map(element => (element as HTMLAnchorElement).href));
    const index = hrefs.findIndex(value => new URL(value).searchParams.get('fs[resource]') === `equals ${resource}`);
    expect(index, 'Generated link must preserve the stored URL after one HTTP decode').toBeGreaterThanOrEqual(0);
    await links.nth(index).click();
    await expect(page.locator('input[name="fs[resource]"]')).toHaveValue(`equals ${resource}`);
    await expect(report.locator(`[data-pageview-id="${ids[i]}"]`)).toHaveCount(1);
    await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
  });

  test(`@compat submitted resource filter preserves ${resource} (#452)`, async ({ page }) => {
    const response = await page.request.post(reportUrl(), { form: { f: 'resource', o: 'equals', v: resource } });
    expect(response.ok()).toBeTruthy();
    const html = await response.text();
    expect(html).toMatch(new RegExp(`data-pageview-id=['"]${ids[i]}['"]`));
    for (const id of ids.filter(id => id !== ids[i])) expect(html).not.toMatch(new RegExp(`data-pageview-id=['"]${id}['"]`));
  });

  test(`@compat saved resource filter preserves ${resource} (#452)`, async ({ page }) => {
    await page.goto(reportUrl());
    const security = await page.locator('#meta-box-order-nonce').inputValue();
    const response = await page.request.post('/wp-admin/admin-ajax.php', { form: {
      action: 'slimstat_manage_filters', security, page: 'slimview1', type: 'save',
      filter_array: JSON.stringify({ resource: ['equals', resource], user_agent: ['equals', marker] }),
    } });
    expect(response.ok()).toBeTruthy();
    await page.reload();
    await page.locator('#slimstat-load-saved-filters').click();
    const links = page.locator('#slim_filters_overlay a.slimstat-filter-link');
    await expect(links.first()).toBeVisible();
    const hrefs = await links.evaluateAll(elements => elements.map(element => (element as HTMLAnchorElement).href));
    const index = hrefs.findIndex(value => new URL(value).searchParams.get('fs[resource]') === `equals ${resource}`);
    expect(index).toBeGreaterThanOrEqual(0);
    await links.nth(index).click();
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report.locator(`[data-pageview-id="${ids[i]}"]`)).toHaveCount(1);
    await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
  });
}
