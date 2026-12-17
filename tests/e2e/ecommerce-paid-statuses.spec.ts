/** @license GPL-2.0-or-later */
import { test, expect } from '@playwright/test';
import { existsSync, readFileSync, rmSync } from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, deployMuPlugin, snapshotOption, restoreOption } from './helpers/setup';
import { WP_ROOT } from './helpers/env';

const source = readFileSync(new URL('./helpers/ecommerce-data.php', import.meta.url), 'utf8').replace(/^<\?php\s*/, '');
function fixture(mode: 'seed' | 'cleanup'): any {
  return JSON.parse(runWordPressFixture(`<?php\n$fixture_mode = '${mode}';\n${source}`));
}

test('custom paid order appears in the dashboard and chart without rebuilding @woocommerce', async ({ page }, testInfo) => {
  test.setTimeout(120_000);
  runWordPressFixture(`<?php
    if ('tests-wordpress' !== DB_NAME || get_option('slimstat_ecommerce_test_fixture', [])) {
      throw new RuntimeException('An empty disposable Ecommerce fixture is required.');
    }
  `);
  const mu = path.join(WP_ROOT, 'wp-content/mu-plugins/slimstat-paid-status-test.php');
  if (existsSync(mu)) throw new Error('Paid-status fixture already exists; refusing to overwrite it.');
  await snapshotOption('slimstat_e2e_paid_statuses');
  await snapshotOption('slimstat_filters');
  deployMuPlugin(fileURLToPath(new URL('./helpers/ecommerce-paid-status-mu-plugin.php', import.meta.url)), mu);
  try {
    runWordPressFixture(`<?php update_option('slimstat_e2e_paid_statuses', []);`);
    const seed = fixture('seed');
    const stored = JSON.parse(runWordPressFixture(`<?php
      add_filter('pre_wp_mail', '__return_true');
      $order = wc_get_order(${seed.primary});
      $order->update_status('shipped');
      \\SlimStat\\Ecommerce\\Integration::sync($order->get_id());
      $db = \\SlimStat\\Ecommerce\\Integration::db();
      echo wp_json_encode($db->get_row($db->prepare('SELECT status, net FROM ' . \\SlimStat\\Ecommerce\\Integration::table() . ' WHERE order_id = %d AND kind = 0', $order->get_id()), ARRAY_A));
    `));
    expect(stored).toEqual({ status: 'shipped', net: '65.000000' });
    await testInfo.attach('stored-custom-order', { body: JSON.stringify(stored), contentType: 'application/json' });
    const day = new Date(seed.start * 1000).toISOString().slice(0, 10);
    const params = new URLSearchParams({ page: 'slimview7', type: 'custom', from: day, to: day, 'fs[addon_ecommerce_currency]': 'equals USD' });
    await page.goto(`/wp-admin/admin.php?${params}`);
    const dashboard = page.locator('[data-ecommerce]');
    await expect(dashboard.locator('[data-metric=net]')).toContainText('50.00');
    // No sync, rebuild, transient purge or order write: only the store's paid-status configuration changes.
    runWordPressFixture(`<?php update_option('slimstat_e2e_paid_statuses', ['shipped']);`);
    await page.reload();
    await expect(dashboard.locator('[data-metric=net]')).toContainText('115.00');
    const series = JSON.parse(await dashboard.locator('[data-series]').getAttribute('data-series') || '{}');
    expect(series.current.reduce((sum: number, point: { net: number }) => sum + point.net, 0)).toBe(115);
    runWordPressFixture(`<?php update_option('slimstat_e2e_paid_statuses', []);`);
    await page.reload();
    await expect(dashboard.locator('[data-metric=net]')).toContainText('50.00');
  } finally {
    try { fixture('cleanup'); } finally {
      rmSync(mu, { force: true });
      await restoreOption('slimstat_e2e_paid_statuses');
      await restoreOption('slimstat_filters');
      await closeDb();
    }
  }
});
