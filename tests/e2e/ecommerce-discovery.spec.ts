import { test, expect } from '@playwright/test';
import { readFileSync } from 'fs';
import { runWordPressFixture } from './helpers/chart';
import { getProState, setProLicense } from './helpers/pro-state';
import { closeDb, snapshotOption, restoreOption, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions } from './helpers/setup';

const source = readFileSync(new URL('./helpers/ecommerce-data.php', import.meta.url), 'utf8').replace(/^<\?php\s*/, '');
const fixture = (mode: string) => JSON.parse(runWordPressFixture(`<?php\n$fixture_mode = '${mode}';\n${source}`));

test('Ecommerce discovery, checkout links and Pro first insights @woocommerce', async ({ page }, testInfo) => {
  test.setTimeout(120_000);
  const pro = await getProState(page);
  await snapshotSlimstatOptions();
  await snapshotOption('active_plugins');
  await snapshotOption('slimstat_ecommerce_state');
  await snapshotOption('slimstat_degradations');
  fixture('cleanup');
  try {
    const seed = fixture('seed');
    runWordPressFixture("<?php wp_slimstat::record_degradation('audit_ecommerce_discovery', 'Synthetic unrelated maintenance notice', 'operational');");
    const day = new Date(seed.start * 1000).toISOString().slice(0, 10);
    await setSlimstatOptions({ async_load: 'on', slimstat_pro_license_key: '', slimstat_pro_license_status: false });
    runWordPressFixture("<?php deactivate_plugins('wp-slimstat-pro/wp-slimstat-pro.php');");
    const scope = new URLSearchParams({ page: 'slimview7', type: 'custom', from: day, to: day });
    await page.goto(`/wp-admin/admin.php?${scope}`);
    const dashboard = page.locator('[data-ecommerce]');
    await expect(dashboard.locator('[data-metric=net]')).toContainText('115.00');
    await expect(dashboard.getByRole('link', { name: 'Unlock Ecommerce insights with Pro' })).toBeVisible();
    await dashboard.locator('[data-ec-export]').first().click();
    await expect(page.getByRole('heading', { name: 'Turn store activity into your next decision' })).toBeVisible();
    await expect(page).toHaveURL(/admin\.php\?page=slimpro&.*utm_campaign=export.*#ss-pro-share$/);
    const [checkout, footerCta] = [page.locator('.ss-pro-cta').first(), page.locator('.ss-pro-cta').last()];
    // The page's own two calls to action; the WordPress menu and the brand bar say it too.
    await expect(page.locator('.ss-pro').getByRole('link', { name: 'Upgrade to Pro' })).toHaveCount(2);
    expect(new URL(await checkout.getAttribute('href') || '').pathname).toBe('/checkout/wp-slimstat-pro');
    expect(new URL(await checkout.getAttribute('href') || '').searchParams.get('tier')).toBe('1-site');
    await expect(checkout).toHaveAttribute('rel', /noopener/);
    expect(new URL(await checkout.getAttribute('href') || '').searchParams.get('utm_content')).toBe('ecommerce-channel');
    const features = page.locator('.ss-pro-feature h3');
    await expect(features).toHaveCount(14);
    await expect(features.first()).toHaveText('Ecommerce Pro');
    await expect(page.locator('#ss-pro-live .ss-pro-lede')).toHaveText(/right now|next visitor arrives/);
    const footer = new URL(await footerCta.getAttribute('href') || '');
    expect(footer.pathname).toBe('/checkout/wp-slimstat-pro');
    expect(footer.searchParams.get('utm_content')).toBe('ecommerce-channel');
    await expect(page.getByText('Will I lose my existing reports or settings?')).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('pro-discovery-desktop.png'), fullPage: true, animations: 'disabled' });
    await page.getByText('Already purchased Pro?', { exact: true }).click();
    await expect(page.getByRole('link', { name: 'Download Pro from your account' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Upload Pro in WordPress' })).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.locator('.ss-pro').evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await page.screenshot({ path: testInfo.outputPath('pro-discovery-mobile.png'), fullPage: true });

    // The traffic-to-orders link must carry a complete scope, including literal tags.
    const campaign = 'discovery & café + 20%';
    runWordPressFixture(`<?php global $wpdb; $fixture=get_option('slimstat_ecommerce_test_fixture'); foreach ($fixture['stats'] as $id) { $wpdb->update($wpdb->prefix.'slim_stats', ['utm_campaign' => ${JSON.stringify(campaign)}], ['id' => $id]); }`);
    scope.set('page', 'slimview5');
    scope.set('fs[utm_source]', 'equals google');
    await page.goto(`/wp-admin/admin.php?${scope}`);
    const campaignReport = page.locator('#slim_p3_04');
    await campaignReport.scrollIntoViewIfNeeded();
    await campaignReport.locator('.slimstat-acquisition__group > summary').filter({ hasText: campaign }).click();
    await expect(campaignReport.getByRole('link', { name: 'View sales in Ecommerce' })).toHaveCount(0);
    if (!pro.pro_installed) return; // Free CI deliberately omits the private Pro plugin.

    runWordPressFixture("<?php $result=activate_plugin('wp-slimstat-pro/wp-slimstat-pro.php'); if(is_wp_error($result)) throw new RuntimeException($result->get_error_message());");
    // Active without a license: Pro stays locked, and the header sends the administrator to License settings.
    await page.reload();
    const notice = page.locator('.slimstat-pro-license-notice:not(.slimstat-custom-db-notice)');
    await expect(page.locator('[data-notice-key=degradation-operational]')).toContainText('Synthetic unrelated maintenance notice');
    await expect(notice).toContainText('its features stay locked until you activate a license for this site');
    await campaignReport.scrollIntoViewIfNeeded();
    await campaignReport.locator('.slimstat-acquisition__group > summary').filter({ hasText: campaign }).click();
    await expect(campaignReport.getByRole('link', { name: 'View sales in Ecommerce' })).toHaveCount(0);
    await notice.getByRole('link', { name: 'Activate license' }).click();
    await expect(page).toHaveURL(/tab=8/);
    await expect(page.getByLabel('License key', { exact: true })).toBeVisible();
    expect(await setProLicense(page, 'valid')).toBe('valid');
    await page.goto(`/wp-admin/admin.php?${scope}`);
    await expect(page.locator('.slimstat-pro-license-notice:not(.slimstat-custom-db-notice)')).toHaveCount(0);
    await campaignReport.scrollIntoViewIfNeeded();
    const campaignGroup = campaignReport.locator('.slimstat-acquisition__group').filter({ hasText: campaign });
    await campaignGroup.locator(':scope > summary').click();
    await campaignGroup.getByRole('link', { name: 'View sales in Ecommerce' }).click();
    expect(new URL(page.url()).searchParams.get('fs[utm_campaign]')).toBe(`equals ${campaign}`);
    await page.locator('#slim_p10_01').scrollIntoViewIfNeeded();
    await expect(dashboard.locator('[data-metric=net]')).toContainText('65.00');
    await expect(page.locator('#slimstat-current-filters')).toContainText(campaign);
    await expect(dashboard).toContainText('Traffic filters are active');
    expect(new URL(page.url()).searchParams.get('fs[utm_source]')).toBe('equals google');

    await page.goto(`/wp-admin/admin.php?${scope}`);
    const channels = page.locator('#slim_p3_03');
    await channels.scrollIntoViewIfNeeded();
    await channels.locator('.slimstat-acquisition__group > summary').filter({ hasText: 'Paid Search' }).click();
    await channels.locator('.slimstat-acquisition__group').filter({ hasText: 'Paid Search' }).getByRole('link', { name: 'View sales in Ecommerce' }).click();
    await page.locator('#slim_p10_01').scrollIntoViewIfNeeded();
    await expect(dashboard.locator('[data-metric=net]')).toContainText('65.00');
    expect(new URL(page.url()).searchParams.get('fs[traffic_channel]')).toBe('equals paid_search');

    await page.evaluate(() => (window as any).deleteUserSetting('slimstat_ec_discover'));
    scope.set('page', 'slimview7'); scope.delete('fs[utm_source]');
    scope.set('fs[utm_campaign]', `equals ${campaign}`);
    await page.goto(`/wp-admin/admin.php?${scope}#ss-ec-panel-campaign`);
    await page.locator('#slim_p10_01').scrollIntoViewIfNeeded();
    await expect(dashboard.getByRole('tabpanel', { name: 'Campaigns', exact: true })).toBeVisible();
    await expect(dashboard.getByRole('heading', { name: 'Your Pro reports are ready' })).toBeVisible();
    await expect(dashboard.getByRole('link', { name: 'See what Pro adds to Ecommerce' })).toHaveCount(0);
    await dashboard.getByRole('button', { name: 'Open campaigns report' }).click();
    const exportUrl = new URL(await dashboard.getByRole('tabpanel', { name: 'Campaigns', exact: true }).getByRole('link', { name: 'Export CSV' }).getAttribute('href') || '');
    expect(exportUrl.searchParams.get('fs[utm_campaign]')).toBe(`equals ${campaign}`);
    await dashboard.getByRole('button', { name: 'Open coupons report' }).click();
    await expect(dashboard.getByRole('tabpanel', { name: 'Coupons', exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('pro-first-insights-mobile.png'), fullPage: true });
    await expect(dashboard.getByRole('link', { name: 'Check your update license' })).toHaveCount(0);
    await page.goto('/wp-admin/admin.php?page=slimpro');
    await expect(page.getByRole('heading', { name: 'What Pro adds to your reports' })).toBeVisible();
    await expect(page.getByText('Pro is active on this site')).toBeVisible();
    await expect(page.locator('.ss-pro-feature h3')).toHaveCount(14);
    await expect(page.getByRole('link', { name: 'Upgrade to Pro' })).toHaveCount(0);
    await expect(page.getByText('Will I lose my existing reports or settings?')).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Upload Pro in WordPress' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Set up email reports' })).toBeVisible();
    await page.getByRole('link', { name: 'Compare campaign revenue' }).click();
    await page.locator('#slim_p10_01').scrollIntoViewIfNeeded();
    await expect(dashboard.getByRole('tabpanel', { name: 'Campaigns', exact: true })).toBeVisible();
  } finally {
    fixture('cleanup');
    await restoreOption('active_plugins');
    await restoreOption('slimstat_ecommerce_state');
    await restoreOption('slimstat_degradations');
    await restoreSlimstatOptions();
    await closeDb();
  }
});
