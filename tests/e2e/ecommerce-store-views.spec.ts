/** End-to-end merchant decisions: comparison, historical currency, private views and native boxes. */
import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { runWordPressFixture } from './helpers/chart';
import { requireProBooted } from './helpers/pro-state';
import { closeDb } from './helpers/setup';
const source = readFileSync(new URL('./helpers/ecommerce-data.php', import.meta.url), 'utf8').replace(/^<\?php\s*/, '');
const fixture = (mode: string) => JSON.parse(runWordPressFixture(`<?php\n$fixture_mode = '${mode}';\n${source}`));

test('merchant compares countries, saves the decision and builds a scoped Overview box @woocommerce', async ({ page }, info) => {
  test.setTimeout(120_000);
  page.setDefaultTimeout(15_000);
  await requireProBooted(page);
  fixture('cleanup');
  runWordPressFixture(`<?php
    wp_set_current_user(get_user_by('login', 'admin')->ID);
    update_option('ss_store_view_qa_backup', get_user_meta(get_current_user_id(), 'slimstat_store_views_' . get_current_blog_id(), true), false);
    delete_user_meta(get_current_user_id(), 'slimstat_store_views_' . get_current_blog_id());
  `);
  try {
    const seed = fixture('seed');
    runWordPressFixture(`<?php
      $f=get_option('slimstat_ecommerce_test_fixture');
      foreach ($f['orders'] as $id) {
        $o=wc_get_order($id); $o->set_billing_country($id === $f['primary'] ? 'GB' : 'US');
        if ('EUR' === $o->get_currency()) { $o->update_meta_data('_wcpay_multi_currency_order_exchange_rate', '0.8'); $o->update_meta_data('_wcpay_multi_currency_order_default_currency', 'USD'); }
        $o->save(); \\Automattic\\WooCommerce\\Admin\\API\\Reports\\Orders\\Stats\\DataStore::sync_order($id); \\SlimStat\\Ecommerce\\Integration::sync($id);
      }
    `);
    const day = new Date(seed.start * 1000).toISOString().slice(0, 10);
    const scope = new URLSearchParams({ page: 'slimview7', type: 'custom', from: day, to: day, 'fs[addon_ecommerce_currency]': 'equals USD' });
    await page.goto('/wp-admin/admin.php?' + scope);
    const dashboard = page.locator('[data-ecommerce]');
    await expect(dashboard.locator('[data-metric=net]')).toContainText('115.00');
    await dashboard.getByRole('link', { name: 'Compare two groups', exact: true }).click();
    await expect(dashboard.locator('.ss-ec-comparison-report')).toBeFocused();
    await expect(dashboard.locator('.ss-ec-comparison-report')).toHaveAttribute('open', '');
    await dashboard.getByRole('button', { name: 'UK vs US', exact: true }).click();
    const comparison = dashboard.locator('[data-ec-comparison] > table').first();
    await expect(comparison).toContainText('65.00');
    await expect(comparison).toContainText('50.00');
    await expect(comparison).not.toContainText('Conversion');
    await dashboard.getByRole('link', { name: 'Save comparison', exact: true }).click();
    await expect(dashboard.locator('[data-ec-saved]')).toBeFocused();
    await dashboard.getByLabel('View name', { exact: true }).fill('QA UK and US');
    await dashboard.getByRole('button', { name: 'Save current view', exact: true }).click();
    await expect(page).toHaveURL(/ec_view=[a-f0-9]{32}/);
    await page.reload();
    await dashboard.locator('[data-ec-saved] > summary').click();
    await dashboard.getByRole('link', { name: 'QA UK and US', exact: true }).click();
    await expect(comparison).toContainText('65.00');
    await expect(comparison).toContainText('50.00');
    await expect(page).toHaveURL(/ec_view=[a-f0-9]{32}/);

    const overview = new URLSearchParams(scope); overview.set('page', 'slimview2');
    await page.goto('/wp-admin/admin.php?' + overview);
    await page.locator('#slim_p10_store_net').first().scrollIntoViewIfNeeded();
    await page.getByRole('link', { name: 'Create a Store report box', exact: true }).first().click();
    await expect(page).toHaveURL(/#ss-ec-build-box$/);
    const builder = dashboard.locator('form[data-ec-metrics]');
    await expect(builder.getByLabel('Box name')).toBeFocused();
    await expect(dashboard.locator('[data-metric=net]')).toContainText('115.00');
    // Opening the builder must load secondary dimensions before offering their filters.
    await builder.getByLabel('Order filter').selectOption('device');
    await expect(builder.locator('[data-ec-filter-value] option')).not.toHaveCount(0);
    await builder.getByLabel('Box name').fill('QA UK product sales');
    await builder.getByLabel('Group by').selectOption('product');
    await expect(builder.locator('select[name=metric] option[value=rate]')).toHaveJSProperty('disabled', true);
    await builder.getByRole('combobox', { name: 'Measure', exact: true }).selectOption('net');
    await builder.getByLabel('Order filter').selectOption('country');
    await builder.getByRole('combobox', { name: 'Value', exact: true }).selectOption('GB');
    await builder.getByRole('button', { name: 'Create on Overview' }).click();
    await expect(page).toHaveURL(/page=slimview2/);
    await expect(page).toHaveURL(new RegExp('from=' + day));
    await expect(page).toHaveURL(/#slim_p10_view_[a-f0-9]{32}$/);
    const box = page.locator('[id^=slim_p10_view_]').filter({ hasText: /QA UK product\s*sales/ });
    await expect(box).toBeInViewport();
    await expect(box).toContainText('60.00');
    await expect(box).not.toContainText('65.00'); // Product subtotal excludes the order's fee.

    await page.goto('/wp-admin/admin.php?page=slimlayout');
    await page.getByRole('link', { name: 'Create a Store report box', exact: true }).click();
    await expect(builder.getByLabel('Box name')).toBeFocused();

    scope.set('fs[addon_ecommerce_currency]', 'equals ALL');
    await page.goto('/wp-admin/admin.php?' + scope);
    await expect(dashboard.locator('[data-metric=net]')).toContainText('365.00');
    await expect(dashboard.locator('.ss-ec-currency')).toContainText('converted');
    await dashboard.locator('.ss-ec-more > summary').click();
    await dashboard.locator('.ss-ec-cohorts > summary').click();
    await dashboard.getByRole('button', { name: 'Load customer cohorts' }).click();
    await expect(dashboard.locator('.ss-ec-cohorts')).toContainText('Customer value through the selected end date');
    await expect(dashboard.locator('.ss-ec-cohorts')).toContainText('Observed value, not a forecast');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await dashboard.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await page.screenshot({ path: info.outputPath('merchant-comparison-cohorts-mobile.png'), fullPage: true });

    const security = await dashboard.locator('[data-ec-saved]').getAttribute('data-security');
    const config = JSON.parse(await dashboard.locator('form[data-ec-save]').first().getAttribute('data-config') || '{}');
    config.name = 'Rejected private filter'; config.filters = { ip: ['equals', '192.0.2.1'] };
    const denied = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_store_view', security: security!, config: JSON.stringify(config) } });
    expect(denied.status()).toBe(400);
    const nonceDenied = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_store_view', config: JSON.stringify(config) } });
    expect(nonceDenied.status()).toBe(403);
    expect(runWordPressFixture(`<?php wp_set_current_user(get_users(['role' => 'author', 'number' => 1])[0]->ID); echo wp_json_encode(\\WpSlimstatPro\\Addon\\Addons\\EcommerceViews::all());`)).toBe('[]');
  } finally {
    fixture('cleanup');
    runWordPressFixture(`<?php
      wp_set_current_user(get_user_by('login', 'admin')->ID);
      $old=get_option('ss_store_view_qa_backup'); $key='slimstat_store_views_' . get_current_blog_id();
      if ('' === $old) { delete_user_meta(get_current_user_id(), $key); } else { update_user_meta(get_current_user_id(), $key, $old); }
      delete_option('ss_store_view_qa_backup');
    `);
    await closeDb();
  }
});
