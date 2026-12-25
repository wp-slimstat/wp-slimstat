/**
 * Settings redesign (2026-11-13): goal-based tabs must not change a single saved byte,
 * old links to moved settings still land on them, search never submits the form,
 * the save bar tracks unsaved changes, and completing the privacy review writes one key.
 */
import { test, expect, type Page } from '@playwright/test';
import { unserialize as phpUnserialize } from 'php-serialize';
import { setSettingsToggle } from './helpers/settings';
import { snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption, getPool, closeDb } from './helpers/setup';
import { runWordPressFixture } from './helpers/chart';
import { BASE_URL } from './helpers/env';

const tabUrl = (tab: number, hash = '') => `${BASE_URL}/wp-admin/admin.php?page=slimconfig&tab=${tab}${hash}`;

async function rawOptions(): Promise<string> {
  const [rows]: any = await getPool().query("SELECT option_value FROM wp_options WHERE option_name='slimstat_options'");
  return String(rows[0].option_value);
}

async function save(page: Page): Promise<void> {
  await page.locator('input.slimstat-settings-button[type="submit"]').click();
  await page.waitForLoadState('load');
  // Tab 2 reports a scheduled geolocation download instead when the DB-IP file is missing (fresh sites).
  await expect(page.locator('.slimstat-notice').filter({ hasText: /Your new settings have been saved|geolocation database update has been scheduled/ })).toBeVisible();
}

test.describe('Settings redesign keeps every saved setting', () => {
  test.describe.configure({ mode: 'serial' });
  test.beforeEach(async () => { await snapshotSlimstatOptions(); });
  test.afterEach(async () => { await restoreSlimstatOptions(); });
  test.afterAll(async () => { await closeDb(); });

  test('setting hints expand by keyboard without changing a value or submitting', async ({ page }) => {
    await setSlimstatOptions({ gdpr_enabled: 'on', consent_strict: 'on' });
    const before = await rawOptions();
    await page.goto(tabUrl(9));
    const row = page.locator('#slimstat-setting-consent_strict');
    const help = row.locator('.slimstat-setting-help');
    await expect(help).not.toHaveAttribute('open', '');
    await expect(row.locator('.slimstat-setting-hint')).toContainText('Off: limited counts may continue');
    await help.locator('summary').focus();
    await page.keyboard.press('Enter');
    await expect(help).toHaveAttribute('open', '');
    await expect(help).toContainText('Declining or withdrawing consent');
    await page.keyboard.press('Space');
    await expect(help).not.toHaveAttribute('open', '');
    await expect(page.locator('#consent_strict')).toBeChecked();
    expect(await rawOptions()).toBe(before);
  });

  test('compact privacy setup keeps actions and deletion warnings visible on mobile', async ({ page }) => {
    await setSlimstatOptions({ privacy_review_notice: 'yes', gdpr_enabled: 'on' });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(tabUrl(9));
    await expect(page.locator('.slimstat-settings-steps')).toBeVisible();
    await expect(page.locator('.slimstat-settings-setup')).not.toHaveAttribute('open', '');
    await expect(page.locator('.slimstat-settings-saved')).not.toHaveAttribute('open', '');
    await page.locator('.slimstat-settings-saved summary').click();
    await expect(page.locator('.slimstat-settings-saved')).toContainText('Personal data in reports');
    await expect(page.locator('#slimstat-setting-archive_retention_days .slimstat-setting-hint')).toContainText('Permanently deletes');
    await page.locator('#slimstat-setting-hash_ip summary').click();
    await expect(page.locator('#slimstat-setting-hash_ip .slimstat-setting-help')).toHaveAttribute('open', '');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });

  test('privacy help works without JavaScript and keeps the stored choices', async ({ browser, page }) => {
    await setSlimstatOptions({ gdpr_enabled: 'on', consent_strict: 'on' });
    const before = await rawOptions();
    const context = await browser.newContext({ javaScriptEnabled: false, storageState: await page.context().storageState() });
    try {
      const nojs = await context.newPage();
      await nojs.goto(tabUrl(9));
      const help = nojs.locator('#slimstat-setting-consent_strict .slimstat-setting-help');
      await help.locator('summary').click();
      await expect(help).toHaveAttribute('open', '');
      await expect(nojs.locator('#consent_strict')).toHaveAttribute('aria-describedby', 'slimstat-hint-consent_strict');
      expect(await rawOptions()).toBe(before);
    } finally { await context.close(); }
  });

  test('privacy stays useful in Free and Pro, with upgrade value on the Pro settings tab', async ({ page }) => {
    await snapshotOption('active_plugins');
    const before = await rawOptions();
    try {
      await page.goto(tabUrl(9));
      await expect(page.getByText('Consent, IP protection, retention and personal-data requests are included in Free.', { exact: false })).toBeVisible();
      await expect(page.locator('.slimstat-settings-status .slimstat-upgrade-action')).toHaveCount(0);
      runWordPressFixture("<?php require_once ABSPATH . 'wp-admin/includes/plugin.php'; deactivate_plugins('wp-slimstat-pro/wp-slimstat-pro.php', true);");
      await page.goto(tabUrl(9));
      await expect(page.getByText('Consent, IP protection, retention and personal-data requests are included in Free.', { exact: false })).toBeVisible();
      await page.goto(tabUrl(7));
      await expect(page.locator('.slimstat-settings-preview')).toContainText('find page friction with visual heatmaps');
      await expect(page.locator('.slimstat-settings-preview')).toContainText('Pro follows your existing consent and privacy settings');
      await expect(page.locator('.slimstat-settings-preview .slimstat-upgrade-action')).toHaveCount(1);
      await page.goto(tabUrl(8));
      await expect(page.locator('.slimstat-settings-preview')).toContainText('Consent and privacy controls are included in Free.');
      expect(await rawOptions()).toBe(before);
    } finally { await restoreOption('active_plugins'); }
  });

  test('saving any tab without changes leaves slimstat_options byte-identical', async ({ page }) => {
    // First save of each tab: every stored value survives. Normalisation may only add keys, store an
    // integer default (auto_purge 420) as the posted string (readers intval() it), and store an unset
    // toggle default 'off' as the 'no' its hidden input posts (readers test 'on' ===).
    // Saving tab 2 also syncs the legacy enable_maxmind flag to the stored provider (as on development);
    // the resolver ignores that flag whenever geolocation_provider is set, so tracking cannot change.
    const same = (v: unknown) => (null !== v && 'object' === typeof v ? v : ('off' === v ? 'no' : String(v)));
    const legacyFlag: Record<string, string> = { maxmind: 'on', dbip: 'no', cloudflare: 'no', disable: 'disable' };
    for (const tab of [1, 9, 2, 3, 4, 5, 6, 10]) {
      const before = phpUnserialize(await rawOptions()) as Record<string, unknown>;
      await page.goto(tabUrl(tab));
      await save(page);
      const after = phpUnserialize(await rawOptions()) as Record<string, unknown>;
      expect(after.geolocation_provider, `first save of tab ${tab} changed geolocation_provider`).toEqual(before.geolocation_provider);
      for (const [key, value] of Object.entries(before)) {
        if ('enable_maxmind' === key && 2 === tab && after[key] === legacyFlag[String(after.geolocation_provider)]) continue;
        expect(same(after[key]), `first save of tab ${tab} changed ${key}`).toEqual(same(value));
      }
    }
    // Then saving again changes nothing at all.
    for (const tab of [1, 9, 2, 3, 4, 5, 6, 10]) {
      const before = await rawOptions();
      await page.goto(tabUrl(tab));
      await save(page);
      expect(await rawOptions(), `tab ${tab} changed stored settings`).toBe(before);
    }
  });

  test('an old link to a moved setting opens it on its new tab', async ({ page }) => {
    // anonymize_ip lived on the Tracker tab (2) before the redesign.
    await page.goto(tabUrl(2, '#anonymize_ip'));
    await expect(page).toHaveURL(/tab=9#anonymize_ip$/);
    await expect(page.locator('#slimstat-setting-anonymize_ip')).toBeInViewport();
    // A setting that did not move stays put.
    await page.goto(tabUrl(2, '#session_duration'));
    await expect(page).toHaveURL(/tab=2#session_duration$/);
  });

  test('search finds settings by synonym, works by keyboard and never submits the form', async ({ page }) => {
    await page.goto(tabUrl(1));
    const before = await rawOptions();
    const input = page.getByRole('combobox', { name: 'Search settings' });
    await input.fill('returning visitors');
    const list = page.getByRole('listbox', { name: 'Matching settings' });
    await expect(list).toBeVisible();
    await expect(input).toHaveAttribute('aria-expanded', 'true');
    await expect(list.getByRole('option').first()).toContainText('Use cookies to recognize returning visitors');

    await input.press('Escape');
    await expect(list).toBeHidden();
    await input.fill('zzzz-no-such-setting');
    await expect(list).toContainText('No settings match');
    await input.press('Enter');
    await expect(page).toHaveURL(/tab=1$/);

    await input.fill('dnt');
    await input.press('ArrowDown');
    await expect(list.getByRole('option').first()).toHaveAttribute('aria-selected', 'true');
    await input.press('Enter');
    await expect(page).toHaveURL(/tab=9#slimstat-setting-do_not_track$/);
    expect(await rawOptions()).toBe(before);
  });

  test('privacy setup links explain a hidden consent source without enabling tracking', async ({ page }) => {
    await setSlimstatOptions({ gdpr_enabled: 'off', privacy_review_notice: 'yes' });
    const before = await rawOptions();
    await page.goto(tabUrl(9));
    await page.getByRole('link', { name: 'Choose a consent source', exact: true }).click();
    await expect(page.locator('#gdpr_enabled')).toBeFocused();
    await expect(page.locator('.slimstat-settings-search__hint')).toContainText('hidden until');
    await expect(page.locator('#gdpr_enabled')).not.toBeChecked();
    expect(await rawOptions()).toBe(before);
  });

  test('save bar shows unsaved changes and clears when they are undone', async ({ page }) => {
    await page.goto(tabUrl(1));
    const status = page.locator('.slimstat-save-bar__status');
    const toggle = page.locator('#add_dashboard_widgets');
    const was = await toggle.isChecked();
    await expect(status).toHaveText('');

    await setSettingsToggle(toggle, !was);
    await expect(status).toHaveText('You have unsaved changes.');
    const warns = () => page.evaluate(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; });
    expect(await warns()).toBe(true);

    await setSettingsToggle(toggle, was);
    await expect(status).toHaveText('');
    expect(await warns()).toBe(false);
  });

  test('edits in the Custom CSS code editor count as unsaved changes', async ({ page }) => {
    await page.goto(tabUrl(3));
    const status = page.locator('.slimstat-save-bar__status');
    await page.locator('#slimstat-setting-custom_css .CodeMirror').click();
    await page.keyboard.type('a');
    await expect(status).toHaveText('You have unsaved changes.');
    await page.evaluate(() => (document.querySelector('#slimstat-setting-custom_css .CodeMirror') as any).CodeMirror.undo());
    await expect(status).toHaveText('');
  });

  test('search for a setting hidden by another opens the one that shows it', async ({ page }) => {
    await setSlimstatOptions({ gdpr_enabled: 'off' });
    const before = await rawOptions();
    await page.goto(tabUrl(1));
    const input = page.getByRole('combobox', { name: 'Search settings' });
    await input.fill('accept button');
    await expect(page.getByRole('listbox', { name: 'Matching settings' }).getByRole('option').first()).toContainText('Accept button label');
    await input.press('Enter');
    await expect(page).toHaveURL(/tab=9#slimstat-setting-gdpr_enabled$/);
    await expect(page.locator('.slimstat-settings-search__hint')).toHaveText('“Accept button label” is hidden until you change “Require visitor consent”.');
    await expect(page.locator('#gdpr_enabled')).toBeFocused();
    expect(await rawOptions()).toBe(before);
  });

  test('a consent source whose plugin is inactive survives saves and the privacy review', async ({ page }) => {
    // With WP Consent API inactive the stored choice stays selected and identifying tracking fails closed.
    await setSlimstatOptions({ privacy_review_notice: 'yes', gdpr_enabled: 'on', consent_strict: 'off', consent_integration: 'wp_consent_api', use_slimstat_banner: 'off', set_tracker_cookie: 'on' });
    const before = phpUnserialize(await rawOptions()) as Record<string, unknown>;
    await snapshotOption('active_plugins');
    try {
      runWordPressFixture("<?php update_option('active_plugins', array_values(array_filter(get_option('active_plugins'), static fn($plugin) => 0 !== strpos($plugin, 'wp-consent-api/'))));");
      await page.goto(tabUrl(9));
      await expect(page.getByText('Required, but no working consent source: only limited counts are collected'), 'WP Consent API must be inactive for this test to mean anything').toBeVisible();
      await expect(page.locator('#consent_integration')).toHaveValue('wp_consent_api');
      await page.getByRole('button', { name: 'Dismiss privacy review reminder' }).click();
      await page.waitForLoadState('load');
      await expect(page.getByText('Privacy reminder dismissed. Your tracking settings have not changed.')).toBeVisible();
      const reviewed = { ...before, privacy_review_notice: 'no' };
      expect(phpUnserialize(await rawOptions())).toEqual(reviewed);
      for (const tab of [2, 9]) {
        await page.goto(tabUrl(tab));
        await save(page);
        const after = phpUnserialize(await rawOptions()) as Record<string, unknown>;
        expect([after.consent_integration, after.use_slimstat_banner], `saving tab ${tab} changed the consent source`).toEqual(['wp_consent_api', 'off']);
      }
    } finally {
      await restoreOption('active_plugins');
    }
  });

  test('completing the privacy review writes only privacy_review_notice', async ({ page }) => {
    // Isolate the review reminder from the warning about active tracking without consent checks.
    await setSlimstatOptions({ privacy_review_notice: 'yes', gdpr_enabled: 'off', is_tracking: 'off' });
    const before = phpUnserialize(await rawOptions()) as Record<string, unknown>;
    const [meta]: any = await getPool().query("SELECT umeta_id, meta_value FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1'");
    await getPool().query("DELETE FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1'");
    try {
      await page.goto(`${BASE_URL}/wp-admin/index.php`);
      await expect(page.getByText('Review SlimStat privacy settings for your visitors.')).toBeVisible();

      await page.goto(tabUrl(9));
      await expect(page.getByRole('heading', { name: 'Privacy setup' })).toBeVisible();
      await page.getByRole('button', { name: 'Dismiss privacy review reminder' }).click();
      await page.waitForLoadState('load');
      await expect(page.getByText('Privacy reminder dismissed. Your tracking settings have not changed.')).toBeVisible();
      await expect(page.getByText('Privacy reminder dismissed. Consent behavior has not been automatically verified.')).toBeVisible();
      expect(phpUnserialize(await rawOptions())).toEqual({ ...before, privacy_review_notice: 'no' });

      await page.goto(`${BASE_URL}/wp-admin/index.php`);
      await expect(page.getByText('Review SlimStat privacy settings for your visitors.')).toHaveCount(0);
    } finally {
      await getPool().query("DELETE FROM wp_usermeta WHERE user_id=1 AND meta_key='slimstat_notice_dismissals_1'");
      if (meta.length) {
        await getPool().query("INSERT INTO wp_usermeta (umeta_id, user_id, meta_key, meta_value) VALUES (?, 1, 'slimstat_notice_dismissals_1', ?)", [meta[0].umeta_id, meta[0].meta_value]);
      }
    }
  });

  test('privacy-safe settings change nothing until the button is clicked, then exactly the listed settings', async ({ page }) => {
    // An updated site: privacy settings as older versions saved them ('no' is what the form stores for off).
    await setSlimstatOptions({ privacy_review_notice: 'yes', gdpr_enabled: 'off', anonymize_ip: 'no', set_tracker_cookie: 'on', do_not_track: 'off', mask_personal_data: 'off' });
    const raw = await rawOptions();
    const before = phpUnserialize(raw) as Record<string, unknown>;

    await page.goto(tabUrl(9));
    const offer = page.locator('.slimstat-settings-status__safe');
    await expect(offer.locator('li')).toHaveCount(5);
    for (const tab of [1, 2, 9]) {
      await page.goto(tabUrl(tab));
      expect(await rawOptions(), `opening tab ${tab} must not write a setting`).toBe(raw);
    }

    await offer.getByRole('button', { name: 'Reduce data collection' }).click();
    await page.waitForLoadState('load');
    await expect(page.getByText('Data collection reduced. Review consent, retention and your privacy notice next.')).toBeVisible();
    expect(phpUnserialize(await rawOptions())).toEqual({ ...before, gdpr_enabled: 'on', anonymize_ip: 'on',
      set_tracker_cookie: 'off', do_not_track: 'on', mask_personal_data: 'on', privacy_review_notice: 'yes' });
    await expect(page.locator('.slimstat-settings-status__safe'), 'nothing left to offer once the settings match').toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Privacy setup' })).toBeVisible();
  });

  test('an erasure request by IP address clears identity on that address only and refuses an incomplete address', async ({ page }) => {
    const marker = `/erase-ip-${Date.now()}`;
    const [target, other] = ['198.51.100.213', '198.51.100.214'];
    const insert = (ip: string, n: number) => getPool().query(
      'INSERT INTO wp_slim_stats (resource, ip, username, email, fingerprint, dt) VALUES (?, ?, ?, ?, ?, UNIX_TIMESTAMP())',
      [`${marker}-${n}`, ip, 'erase-me', 'erase-me@example.test', 'f'.repeat(32)]);
    const records = async () => {
      const [rows]: any = await getPool().query('SELECT ip, username, email, fingerprint FROM wp_slim_stats WHERE resource LIKE ? ORDER BY resource', [`${marker}-%`]);
      return rows.map((row: any) => ({ ...row }));
    };
    const request = async (ip: string) => {
      await page.locator('.slimstat-settings-erasure > summary').click();
      await page.locator('#slimstat-erase-ip').fill(ip);
      await page.getByRole('button', { name: 'Clear IP and visitor identity fields' }).click();
      await page.waitForLoadState('load');
    };
    try {
      await insert(target, 1);
      await insert(target, 2);
      await insert(other, 3);
      const raw = await rawOptions();
      const stored = await records();
      expect(stored).toHaveLength(3);

      await page.goto(tabUrl(9));
      await request('198.51.100');
      await expect(page.getByText('Enter one complete IPv4 or IPv6 address.')).toBeVisible();
      expect(await records(), 'a refused request must change no record').toEqual(stored);

      await request(target);
      await expect(page.getByText(`Cleared IP and visitor identity fields in 2 pageview record(s) matching ${target}.`)).toBeVisible();
      const cleared = { ip: '0.0.0.0', username: '', email: '', fingerprint: '' };
      expect(await records()).toEqual([cleared, cleared, stored[2]]);

      await request(target);
      await expect(page.getByText(`No pageview identity fields matched IP ${target}. Other stored data was not checked.`)).toBeVisible();
      expect(await rawOptions(), 'an erasure request must not write a setting').toBe(raw);
    } finally {
      await getPool().query('DELETE FROM wp_slim_stats WHERE resource LIKE ?', [`${marker}-%`]);
    }
  });
});
