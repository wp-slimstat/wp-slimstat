import { test, expect } from '@playwright/test';
import { runWordPressFixture } from './helpers/chart';
import { BASE_URL, ADMIN_USER } from './helpers/env';

const url = `${BASE_URL}/wp-admin/admin.php?page=slimconfig&tab=9`;
const fixture = (code: string) => runWordPressFixture(`<?php
if (!preg_match('/^tests?[-_]|^wordpress$|^wp[-_]?env/i', DB_NAME)) { throw new RuntimeException('Disposable database required'); }
$user = get_user_by('login', ${JSON.stringify(ADMIN_USER)});
wp_set_current_user($user->ID);
$key = 'slimstat_stored_scan_' . $user->ID;
$db = wp_slimstat::$wpdb;
$table = $GLOBALS['wpdb']->prefix . 'slim_stats';
${code}`);

test.describe('Historical pageview privacy checks', () => {
  let state: any;
  let optionsHash: string;
  test.beforeEach(() => {
    state = JSON.parse(fixture("echo wp_json_encode(get_transient($key)); delete_transient($key);"));
    optionsHash = fixture("echo hash('sha256', serialize(get_option('slimstat_options')));").trim();
    fixture("for ($i=0; $i<501; $i++) { $db->insert($table, ['resource'=>'/stored-scan-e2e?email=private%40example.invalid', 'email'=>'private@example.invalid', 'dt'=>time()]); }");
  });
  test.afterEach(() => {
    fixture("$db->query(\"DELETE FROM {$table} WHERE resource='/stored-scan-e2e?email=private%40example.invalid'\");");
    const saved = Buffer.from(JSON.stringify(state)).toString('base64');
    fixture(`$saved = json_decode(base64_decode('${saved}'), true); $saved === false ? delete_transient($key) : set_transient($key, $saved, DAY_IN_SECONDS);`);
    expect(fixture("echo hash('sha256', serialize(get_option('slimstat_options')));").trim()).toBe(optionsHash);
  });

  test('scan can pause, resume after reload and finish without exposing values or saving settings', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(url);
    let panel = page.locator('#slimstat-stored-data-scan');
    await panel.locator('summary').first().click();
    await expect(panel).toContainText('No scan results yet');
    // Let Pause happen while the first request is in flight.
    await page.route('**/*action=scan-stored-data*', async route => {
      await new Promise(resolve => setTimeout(resolve, 300));
      await route.continue();
    });
    await panel.getByRole('button', { name: 'Start scan', exact: true }).click();
    await panel.getByRole('button', { name: 'Pause scan', exact: true }).click();
    await expect(panel.getByRole('button', { name: 'Continue scan', exact: true })).toBeEnabled();
    await page.reload();
    panel = page.locator('#slimstat-stored-data-scan');
    await expect(panel).toContainText('Scan paused:');
    await panel.getByRole('button', { name: 'Continue scan', exact: true }).click();
    await expect(panel.locator('.slimstat-scan-status')).toContainText('Scan complete:', { timeout: 30000 });
    await expect(panel).not.toContainText('private@example.invalid');
    await expect(panel).not.toContainText('private%40example.invalid');
    const liveCount = panel.getByRole('row', { name: /Email or username fields/ }).locator('td').first();
    expect(Number((await liveCount.innerText()).replace(/\D/g, ''))).toBeGreaterThanOrEqual(501);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    expect(Number(fixture("echo $db->get_var(\"SELECT COUNT(*) FROM {$table} WHERE resource='/stored-scan-e2e?email=private%40example.invalid'\");").trim())).toBe(501);
  });

  test('native form works without JavaScript and an invalid nonce cannot advance progress', async ({ browser, page }) => {
    const context = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
      const nojs = await context.newPage();
      await nojs.goto(url);
      const panel = nojs.locator('#slimstat-stored-data-scan');
      await panel.locator('summary').first().click();
      await panel.getByRole('button', { name: 'Start scan', exact: true }).click();
      await expect(panel).toContainText('250 pageviews checked');
      const progress = await panel.getAttribute('data-progress');
      const response = await context.request.post(`${url}&action=scan-stored-data`, { form: { slimstat_scan: 'continue', slimstat_update_settings: 'invalid' } });
      expect(await response.text()).toContain(`data-progress="${progress}"`);
      await panel.getByRole('button', { name: 'Continue scan', exact: true }).click();
      await expect(panel).toContainText('500 pageviews checked');
    } finally { await context.close(); }
  });

  test('failed request stops the loop and leaves an actionable message', async ({ page }) => {
    await page.goto(url);
    const panel = page.locator('#slimstat-stored-data-scan');
    await panel.locator('summary').first().click();
    let requests = 0;
    await page.route('**/*action=scan-stored-data*', async route => { requests++; await route.fulfill({ status: 503, body: 'Unavailable' }); });
    await panel.getByRole('button', { name: 'Start scan', exact: true }).click();
    await expect(panel.locator('.slimstat-scan-status')).toContainText('Reload this page');
    await expect(panel.getByRole('button', { name: 'Start scan', exact: true })).toBeEnabled();
    await expect(panel.getByRole('button', { name: 'Start scan', exact: true })).toBeFocused();
    expect(requests).toBe(1);
  });

  test('real database scan preserves history, handles legacy archives and rejects failed reads', () => {
    expect(runWordPressFixture("<?php require WP_PLUGIN_DIR . '/wp-slimstat/tests/privacy-stored-data-wp-test.php';")).toContain('PASS: real MySQL bounded scan');
  });
});
