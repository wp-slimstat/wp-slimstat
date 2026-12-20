import { test, expect } from '@playwright/test';
import { ADMIN_USER } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, getPool, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption } from './helpers/setup';

test.use({ viewport: { width: 1600, height: 900 } });

const marker = `resource-filters-${Date.now()}`;
const resources = ['/wordpress/?page_id=3401', '/wordpress/?page_id=3402&preview=true', '/caf%c3%a9/?p=3403', '/a+b/100%/?p=3404', '/a%20b/?p=3405', '/a&&&b/?p=3406', '/?s=hello%20world', '/?utm_campaign=qa+%26+smoke+%22test%22'];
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
  const rows = JSON.parse(runWordPressFixture(`<?php
global $wpdb;
$resources = json_decode(base64_decode('${Buffer.from(JSON.stringify(resources)).toString('base64')}'), true);
$rows = [];
foreach ($resources as $i => $resource) {
    $result = \\SlimStat\\Tracker\\Storage::insertRow([
        // The last fixture reproduces the literal historical value reported in #459.
        'resource' => $i === 7 ? $resource : \\SlimStat\\Tracker\\Processor::sanitizeResource($resource),
        'dt' => wp_slimstat::now() - $i, 'visit_id' => 452000 + $i, 'ip' => '192.0.2.45',
        'browser' => 'Firefox', 'platform' => 'linux', 'user_agent' => '${marker}',
    ], $wpdb->prefix . 'slim_stats');
    if (!$result->isStored()) { throw new RuntimeException('Resource fixture was not stored: ' . $result->error()); }
    $rows[] = $wpdb->get_row($wpdb->prepare("SELECT id, resource FROM {$wpdb->prefix}slim_stats WHERE id = %d", $result->id()), ARRAY_A);
}
echo wp_json_encode($rows);
`)) as Array<{ id: string; resource: string }>;
  expect(rows.map(row => row.resource)).toEqual(resources);
  ids.push(...rows.map(row => Number(row.id)));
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

function reportUrl(resource?: string, operator = 'equals'): string {
  const params = new URLSearchParams({ page: 'slimview1', 'fs[user_agent]': `equals ${marker}` });
  if (resource !== undefined) params.set('fs[resource]', `${operator} ${resource}`);
  return `/wp-admin/admin.php?${params}`;
}

for (const [operator, fragment, index] of [
  ['contains', 'hello+world', 6],
  ['starts_with', '/?s=hello+', 6],
  ['ends_with', '+world', 6],
  ['contains', 'qa+%26', 7],
  ['equals', '/?s=hello+world', 6],
] as const) test(`@compat typed Permalink ${operator} ${fragment} matches stored history (#459)`, async ({ page }) => {
  await page.goto(reportUrl());
  await page.locator('#slimstat-filter-name').selectOption('resource');
  await page.locator('#slimstat-filter-operator').selectOption(operator);
  await page.locator('.slimstat-select-display').click();
  await page.locator('.slimstat-select-search input').fill(fragment);
  await page.locator('#slimstat-filters-form input[type="submit"]').click();
  const report = page.locator('#slim_p7_02');
  await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
  await expect(report.locator(`[data-pageview-id="${ids[index]}"]`)).toHaveCount(1);
});

test('@compat negative partial-plus filter excludes the space match (#459)', async ({ page }) => {
  await page.goto(reportUrl('hello+world', 'does_not_contain'));
  const report = page.locator('#slim_p7_02');
  await expect(report.locator('[data-pageview-id]')).toHaveCount(resources.length - 1);
  await expect(report.locator(`[data-pageview-id="${ids[6]}"]`)).toHaveCount(0);
});

for (const activationKey of ['Enter', 'Space']) {
  test(`@compat apply a Permalink filter using only the keyboard (${activationKey})`, async ({ page }) => {
    await page.goto(reportUrl());
    await page.locator('#slimstat-filter-name').selectOption('resource');
    const display = page.locator('.slimstat-select-display');
    const search = page.locator('.slimstat-select-search input');
    await expect(display).toBeVisible();
    await expect(display).toHaveAccessibleName('Filter value: Select value...');
    await page.locator('#slimstat-filter-operator').focus();
    await page.keyboard.press('Tab');
    await expect(display).toBeFocused();
    await page.keyboard.press(activationKey);
    await expect(search).toBeFocused();
    await expect(display).toHaveAttribute('aria-expanded', 'true');
    await page.keyboard.press('Escape');
    await expect(display).toBeFocused();
    await expect(display).toHaveAttribute('aria-expanded', 'false');
    await page.locator('#slimstat-filter-operator').selectOption(activationKey === 'Enter' ? 'is_empty' : 'is_not_empty');
    await expect(display).toBeDisabled();
    await page.locator('#slimstat-filter-operator').focus();
    await page.keyboard.press('Tab');
    await expect(page.locator('#slimstat-filters-form input[type="submit"]')).toBeFocused();
    await expect(search).toBeHidden();
    await expect(page.locator('#slimstat-filter-value')).toHaveValue('');
    await page.locator('#slimstat-filter-operator').selectOption('equals');
    await expect(display).toBeEnabled();
    await display.focus();
    await page.keyboard.press(activationKey);
    await page.keyboard.type(resources[0]);
    if (activationKey === 'Space') {
      await expect(page.locator('.slimstat-select-option')).toHaveCount(1);
      await page.keyboard.press('Tab');
    }
    await page.keyboard.press('Enter');
    await expect(display).toBeFocused();
    await expect(display).toHaveAttribute('aria-expanded', 'false');
    await expect(display).toHaveAccessibleName(`Filter value: ${resources[0]}`);
    await page.keyboard.press('Tab');
    await expect(page.locator('#slimstat-filters-form input[type="submit"]')).toBeFocused();
    await page.keyboard.press('Enter');
    const report = page.locator('#slim_p7_02');
    await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
    await expect(report.locator(`[data-pageview-id="${ids[0]}"]`)).toHaveCount(1);
  });
}

for (const operator of ['equals', 'contains', 'is_not_equal_to']) {
  test(`@compat ${operator} with a literal space matches the real stored resource (#452)`, async ({ page }) => {
    await page.goto(reportUrl('/a b/?p=3405', operator));
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    const expected = operator === 'is_not_equal_to' ? ids.filter(id => id !== ids[4]) : [ids[4]];
    await expect(report.locator('[data-pageview-id]')).toHaveCount(expected.length);
    for (const id of expected) await expect(report.locator(`[data-pageview-id="${id}"]`)).toHaveCount(1);
  });
}

for (const [i, resource] of resources.entries()) {
  test(`@compat selecting a suggested resource preserves ${resource} (#452)`, async ({ page }) => {
    await page.goto(reportUrl());
    await page.locator('#slimstat-filter-name').selectOption('resource');
    await page.locator('.slimstat-select-display').click();
    const option = page.getByRole('button', { name: resource, exact: true });
    // The initial 500 suggestions can be filled by unrelated analytics rows.
    const searched = page.waitForResponse(response => {
      const body = new URLSearchParams(response.request().postData() || '');
      return body.get('action') === 'slimstat_get_filter_options' && body.get('search') === resource;
    });
    await page.locator('.slimstat-select-search input').fill(resource);
    const result = await (await searched).json();
    expect(result.success).toBe(true);
    expect(result.data).toContain(resource);
    await expect(option).toBeVisible();
    await option.click();
    await page.locator('#slimstat-filters-form input[type="submit"]').click();
    const report = page.locator('#slim_p7_02');
    await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
    await expect(report.locator(`[data-pageview-id="${ids[i]}"]`)).toHaveCount(1);
    if (i === 3) await expect(report.locator('a.slimstat-filter-link[href*="fs%5Bresource%5D"]')).toHaveText(resource);
  });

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
    const index = hrefs.findIndex(value => {
      const filters = new URL(value).searchParams;
      return filters.get('fs[resource]') === `equals ${resource}` && filters.get('fs[user_agent]') === `equals ${marker}`;
    });
    expect(index).toBeGreaterThanOrEqual(0);
    await links.nth(index).click();
    const report = page.locator('#slim_p7_02');
    await report.scrollIntoViewIfNeeded();
    await expect(report.locator(`[data-pageview-id="${ids[i]}"]`)).toHaveCount(1);
    await expect(report.locator('[data-pageview-id]')).toHaveCount(1);
  });
}
