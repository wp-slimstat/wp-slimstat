import { test, expect } from '@playwright/test';
import { runWordPressFixture } from '../../e2e/helpers/chart';
import { BASE_URL } from '../../e2e/helpers/env';
import { snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, getPool, closeDb,
  snapshotOption, restoreAllOptions, installOptionMutator, uninstallOptionMutator } from '../../e2e/helpers/setup';

// Dedicated interoperability lane against the installed Audit plugin, not a mock banner.
// Audit inspects pages; it must never be treated as a source of visitor consent.
test.describe('Cookie Rocks Audit coexistence', () => {
  test.beforeAll(async () => {
    expect(runWordPressFixture("<?php echo is_file(WP_PLUGIN_DIR . '/cookie-rocks/cookie-rocks.php') ? 'yes' : 'no';").trim(), 'Install the real Cookie Rocks Audit package in the disposable site before running this lane').toBe('yes');
    await installOptionMutator();
  });
  test.beforeEach(async () => {
    await snapshotSlimstatOptions();
    await snapshotOption('active_plugins');
    runWordPressFixture(`<?php require_once ABSPATH . 'wp-admin/includes/plugin.php';
      $error = activate_plugin('cookie-rocks/cookie-rocks.php');
      if (is_wp_error($error)) { throw new RuntimeException($error->get_error_message()); }
      update_option('active_plugins', array_values(array_filter(get_option('active_plugins'), static fn($plugin) => !preg_match('~^(cookie-law-info|complianz-gdpr|real-cookie-banner)/~', $plugin))));
      $error = activate_plugin('wp-consent-api/wp-consent-api.php');
      if (is_wp_error($error)) { throw new RuntimeException($error->get_error_message()); }`);
    await setSlimstatOptions({ is_tracking: 'on', ignore_bots: 'off', ignore_wp_users: 'no', ignore_users: '',
      ignore_ip: '', ignore_capabilities: '', do_not_track: 'off', geolocation_provider: 'disabled',
      gdpr_enabled: 'on', consent_strict: 'on', consent_integration: 'slimstat_banner', use_slimstat_banner: 'on',
      anonymous_tracking: 'off', set_tracker_cookie: 'on', anonymize_ip: 'on', hash_ip: 'off' });
  });
  test.afterEach(async () => {
    runWordPressFixture("<?php delete_transient('cookie_rocks_scan_token');");
    await restoreSlimstatOptions();
    await restoreAllOptions();
  });
  test.afterAll(async () => { await uninstallOptionMutator(); await closeDb(); });

  for (const mode of ['on', 'off']) {
    test(`Global Privacy Control stops tracking with Audit active (client=${mode})`, async ({ browser }) => {
      await setSlimstatOptions({ javascript_mode: mode, do_not_track: 'on', consent_integration: 'wp_consent_api', use_slimstat_banner: 'off' });
      const marker = `rocks-gpc-${mode}-${Date.now()}`;
      const context = await browser.newContext({ storageState: { cookies: [], origins: [] }, extraHTTPHeaders: { 'Sec-GPC': '1' } });
      try {
        await context.addCookies([{ name: 'wp_consent_statistics', value: 'allow', url: BASE_URL }]);
        await context.addInitScript(() => Object.defineProperty(navigator, 'globalPrivacyControl', { value: true }));
        const page = await context.newPage();
        await page.goto(`${BASE_URL}/?privacy_audit=${marker}`, { waitUntil: 'networkidle' });
        expect(await page.evaluate(() => (window as any).wp_has_consent('statistics')), 'The API allows statistics; GPC must independently veto tracking').toBe(true);
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
        const [rows]: any = await getPool().query('SELECT COUNT(*) n FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]);
        expect(Number(rows[0].n)).toBe(0);
        expect((await context.cookies()).some(cookie => cookie.name === 'slimstat_tracking_code')).toBe(false);
      } finally { await context.close(); }
    });

    test(`audit scans preserve consent boundaries (client=${mode})`, async ({ browser }) => {
      await setSlimstatOptions({ javascript_mode: mode });
      const marker = `rocks-${mode}-${Date.now()}`;
      const token = marker.replace(/-/g, '');
      runWordPressFixture(`<?php set_transient(\\CookieRocks\\Scan::TOKEN, '${token}', 900);`);
      const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
      const count = async () => {
        const [rows]: any = await getPool().query('SELECT COUNT(*) n FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]);
        return Number(rows[0].n);
      };
      const trackingCookie = async () => (await context.cookies()).some(c => c.name === 'slimstat_tracking_code');
      const savedOptions = async () => {
        const [rows]: any = await getPool().query("SELECT option_value FROM wp_options WHERE option_name='slimstat_options'");
        return rows[0].option_value;
      };
      const before = await savedOptions();
      const scanEntry = `\\CookieRocks\\Scan::PAGES . '_' . md5(\\CookieRocks\\Scan::key('/?privacy_audit=${marker}'))`;
      try {
        const page = await context.newPage();
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        const response = await page.goto(`${BASE_URL}/?privacy_audit=${marker}&crocks_scan=${token}`);
        expect(response?.ok()).toBe(true);
        await expect(page.locator('#slimstat-gdpr-banner')).toBeVisible();
        await page.waitForTimeout(1000);
        expect(await count()).toBe(0);
        expect(await trackingCookie()).toBe(false);
        // The real scan buffer recognized the tracker and stored its page findings.
        const findings = JSON.parse(runWordPressFixture(`<?php
          $entry = get_transient(${scanEntry}); echo wp_json_encode($entry['found'] ?? []);`));
        expect(findings).toContain('wp-slimstat');
        await page.locator('[data-consent="denied"]').click();
        await page.reload();
        await page.waitForTimeout(1000);
        expect(await count()).toBe(0);
        await page.locator('.slimstat-privacy-settings').click();
        await page.locator('[data-consent="accepted"]').click();
        await expect.poll(count).toBe(1);
        await expect.poll(trackingCookie).toBe(true);
        await page.locator('.slimstat-privacy-settings').click();
        await page.locator('[data-consent="denied"]').click();
        await expect.poll(trackingCookie).toBe(false);
        await page.reload();
        await page.waitForTimeout(1000);
        expect(await count()).toBe(1);
        expect(await savedOptions()).toBe(before);
        // The Audit plugin's WP Consent API registration is not itself a consent provider.
        await setSlimstatOptions({ consent_integration: 'wp_consent_api', use_slimstat_banner: 'off' });
        runWordPressFixture(`<?php require_once ABSPATH . 'wp-admin/includes/plugin.php';
          deactivate_plugins('wp-consent-api/wp-consent-api.php');`);
        await page.reload();
        await page.waitForTimeout(1000);
        expect(await count()).toBe(1);
        expect(await trackingCookie()).toBe(false);
        expect(errors).toEqual([]);
      } finally {
        await context.close();
        runWordPressFixture(`<?php delete_transient(${scanEntry});`);
        await getPool().query('DELETE FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]);
      }
    });
  }
});
