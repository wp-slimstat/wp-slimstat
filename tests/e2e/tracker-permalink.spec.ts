/** The bypass preference must remain usable when WordPress has plain permalinks. */
import { test, expect } from '@playwright/test';
import { runWordPressFixture } from './helpers/chart';
import { assertSafeTestDatabase, BASE_URL } from './helpers/env';

const ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';

for (const pretty of [false, true]) {
  test(`bypass with ${pretty ? 'pretty' : 'plain'} permalinks loads JavaScript and records one consented pageview`, async ({ browser }) => {
    assertSafeTestDatabase();
    const marker = `e2e-permalink-${pretty ? 'pretty' : 'plain'}-${Date.now()}`;
    const snapshot = `slimstat_${marker}`;
    runWordPressFixture(`<?php
add_option('${snapshot}', [get_option('slimstat_options'), get_option('permalink_structure')], '', false);
`);
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] }, userAgent: ua });
    try {
      runWordPressFixture(`<?php
$settings = get_option('slimstat_options');
$settings = array_merge($settings, ['tracking_request_method'=>'adblock_bypass', 'javascript_mode'=>'on',
  'gdpr_enabled'=>'on', 'consent_strict'=>'on', 'anonymous_tracking'=>'off', 'use_slimstat_banner'=>'on',
  'consent_integration'=>'', 'ignore_wp_users'=>'no', 'track_users'=>'on', 'ignore_bots'=>'off']);
wp_slimstat::update_option('slimstat_options', $settings);
wp_slimstat::$settings = $settings;
$GLOBALS['wp_rewrite']->set_permalink_structure('${pretty ? '/%postname%/' : ''}');
\\SlimStat\\Providers\\RestApiManager::rewriteRuleRequest();
flush_rewrite_rules();
`);
      const count = () => Number(runWordPressFixture(`<?php
echo wp_slimstat::$wpdb->get_var(wp_slimstat::$wpdb->prepare(
  "SELECT COUNT(*) FROM " . wp_slimstat::$wpdb->prefix . "slim_stats WHERE resource LIKE %s", '%${marker}%'));
`).trim());
      const page = await context.newPage();
      const errors: string[] = [];
      const posts: string[] = [];
      page.on('pageerror', e => errors.push(e.message));
      page.on('request', r => { if (r.method() === 'POST') posts.push(r.url()); });
      const scriptResponse = page.waitForResponse(r => r.request().resourceType() === 'script'
        && (pretty ? /\/[a-f0-9]{32}\.js\//.test(r.url()) : r.url().includes('/wp-slimstat.min.js')));
      await page.goto(`${BASE_URL}/?e2e=${marker}`, { waitUntil: 'networkidle' });
      const script = await scriptResponse;
      expect(script.status()).toBe(200);
      expect(script.headers()['content-type']).toMatch(/javascript/);
      expect((await script.text()).trimStart()).not.toMatch(/^<!doctype|^<html/i);
      const params = await page.evaluate(() => (window as any).SlimStatParams);
      expect(params.transport).toBe(pretty ? 'adblock_bypass' : 'ajax');
      expect(params.gdpr_consent_method).toBe(params.transport);
      if (!pretty) expect(params.ajaxurl_adblock).toBeUndefined();
      expect(count(), 'Strict consent must not insert before approval').toBe(0);
      await page.locator('.slimstat-gdpr-accept').click();
      await expect.poll(count, { timeout: 15_000 }).toBe(1);
      await expect.poll(async () => (await context.cookies()).find(c => c.name === 'slimstat_gdpr_consent')?.value).toBe('accepted');
      await expect.poll(() => page.evaluate(() => String((window as any).SlimStatParams.id || ''))).toMatch(/^[1-9][0-9]*\.[a-f0-9]{64}$/);
      expect(posts.some(url => pretty ? /\/request\/[a-f0-9]{32}\//.test(url) : url.includes('/wp-admin/admin-ajax.php'))).toBe(true);
      await page.reload({ waitUntil: 'networkidle' });
      await expect.poll(count, { timeout: 15_000 }).toBe(2);
      expect(errors).toEqual([]);
      expect(runWordPressFixture("<?php echo get_option('slimstat_options')['tracking_request_method'];").trim()).toBe('adblock_bypass');
    } finally {
      await context.close();
      const cleanup = runWordPressFixture(`<?php
$saved = get_option('${snapshot}');
if (!is_array($saved) || count($saved) !== 2) { throw new RuntimeException('Missing permalink test snapshot'); }
[$settings, $structure] = $saved;
wp_slimstat::update_option('slimstat_options', $settings);
wp_slimstat::$settings = $settings;
$GLOBALS['wp_rewrite']->set_permalink_structure($structure);
flush_rewrite_rules();
$db = wp_slimstat::$wpdb;
$ids = $db->get_col($db->prepare("SELECT id FROM {$db->prefix}slim_stats WHERE resource LIKE %s", '%${marker}%'));
if ($ids) {
  $ids = implode(',', array_map('intval', $ids));
  $db->query("DELETE FROM {$db->prefix}slim_events WHERE id IN ($ids)");
  $db->query("DELETE FROM {$db->prefix}slim_stats WHERE id IN ($ids)");
}
echo 'CLEANUP:' . $db->get_var($db->prepare("SELECT COUNT(*) FROM {$db->prefix}slim_stats WHERE resource LIKE %s", '%${marker}%'));
delete_option('${snapshot}');
`);
      expect(cleanup.trim()).toBe('CLEANUP:0');
    }
  });
}
