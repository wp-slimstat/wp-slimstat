import { test, expect, type Page } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { ADMIN_USER } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';
import { requireProBooted, setProLicense } from './helpers/pro-state';
import { closeDb, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption } from './helpers/setup';

const widget = '#slimstat_dashboard_insights';
const fingerprint = 'dashboard-insights-' + randomUUID();
let layout: string;

async function openWidget(page: Page) {
  const response = await page.goto('/wp-admin/index.php');
  await page.locator(widget).scrollIntoViewIfNeeded();
  return response;
}

function fixture(views = 6, yesterday = 4) {
  return runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') { throw new RuntimeException('Disposable tests-wordpress database required'); }
$db = wp_slimstat::$wpdb;
$table = $GLOBALS['wpdb']->prefix . 'slim_stats';
if (false === $db->query("DELETE FROM {$GLOBALS['wpdb']->prefix}slim_events") || false === $db->query("DELETE FROM $table")) { throw new RuntimeException('Fixture cleanup failed'); }
$now = wp_slimstat::now(); $today = strtotime('today', $now);
for ($i = 0; $i < ${views}; $i++) {
    if (false === $db->insert($table, ['dt' => $now, 'visit_id' => 1 + ($i % 3), 'resource' => '/insight-page-' . ($i % 3), 'fingerprint' => '${fingerprint}', 'browser_type' => 0, 'content_id' => 0, 'ip' => '127.0.0.1'])) { throw new RuntimeException('Fixture insert failed'); }
}
for ($i = 0; $i < ${yesterday}; $i++) {
    if (false === $db->insert($table, ['dt' => $today - 60, 'visit_id' => 10 + ($i % 2), 'resource' => '/yesterday', 'fingerprint' => '${fingerprint}', 'browser_type' => 0, 'content_id' => 0, 'ip' => '127.0.0.1'])) { throw new RuntimeException('Fixture insert failed'); }
}
if ($db->last_error) { throw new RuntimeException($db->last_error); }
$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'");
wp_cache_flush();
echo $db->get_var("SELECT COUNT(*) FROM $table");
`);
}

test.beforeAll(async () => {
  await snapshotSlimstatOptions();
  await snapshotOption('slimstat_e2e_license_state');
  await snapshotOption('slimstat_pro_license_verdict');
  await setSlimstatOptions({ is_tracking: 'on', add_dashboard_widgets: 'on', dashboard_summary: 'on', use_separate_menu: 'no', track_admin_pages: 'no' });
  layout = runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') { throw new RuntimeException('Disposable database required'); }
$user = get_user_by('login', '${ADMIN_USER}'); $saved = [];
foreach (['metaboxhidden_dashboard', 'closedpostboxes_dashboard', 'meta-box-order_dashboard'] as $key) {
    $saved[$key] = ['exists' => metadata_exists('user', $user->ID, $key), 'value' => get_user_meta($user->ID, $key, true)];
    update_user_meta($user->ID, $key, []);
}
echo wp_json_encode($saved);
`);
});

test.afterAll(async () => {
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
if (false === wp_slimstat::$wpdb->delete($GLOBALS['wpdb']->prefix . 'slim_stats', ['fingerprint' => '${fingerprint}'])) throw new RuntimeException('Fixture cleanup failed');
`);
  if (layout) runWordPressFixture(`<?php
$user = get_user_by('login', '${ADMIN_USER}');
$saved = json_decode(base64_decode('${Buffer.from(layout).toString('base64')}'), true);
foreach ($saved as $key => $item) {
    if ($item['exists']) update_user_meta($user->ID, $key, $item['value']);
    else delete_user_meta($user->ID, $key);
}
`);
  await restoreSlimstatOptions();
  await restoreOption('slimstat_e2e_license_state');
  await restoreOption('slimstat_pro_license_verdict');
  await closeDb();
});

test('FREE shows exact counts, a literal drilldown and one labeled PRO preview @compat', async ({ page }) => {
  fixture();
  const license = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'e2e_license', state: 'invalid' } });
  const licenseState = (await license.json()).data.state;
  expect(['invalid', 'no-pro']).toContain(licenseState);
  const response = await openWidget(page);
  expect(await response!.text()).toContain('Loading your stats');
  const panel = page.locator(widget);
  await expect(panel).toContainText('Top pages today');
  await expect(panel.locator('.slimstat-insight__metrics strong')).toHaveText(['3', '6']);
  await expect(panel.locator('.slimstat-insight__metrics small')).toHaveText(['+50.0% vs. yesterday', '+50.0% vs. yesterday']);
  await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(licenseState === 'no-pro' ? 1 : 0);
  const link = panel.locator('.slimstat-insight__pages a').first();
  const url = new URL((await link.getAttribute('href'))!);
  expect(url.searchParams.get('fs[resource]')).toBe('equals /insight-page-0');
  expect(url.searchParams.get('page')).toBe('slimview2');
  if (licenseState === 'no-pro') expect(new URL((await panel.getByRole('link', { name: /See the Pro live chart/ }).getAttribute('href'))!).searchParams.get('utm_content')).toBe('dashboard-home');
});

test('empty data and disabled tracking give useful next steps without upsells @compat', async ({ page }) => {
  fixture(0, 0);
  await openWidget(page);
  await expect(page.locator(widget)).toContainText('No visits recorded yet today');
  await expect(page.locator(widget).getByRole('link', { name: /See the Pro live chart/ })).toHaveCount(0);
  await setSlimstatOptions({ is_tracking: 'no' });
  await page.reload();
  await page.locator(widget).scrollIntoViewIfNeeded();
  await expect(page.locator(widget)).toContainText('Tracking is turned off');
  await setSlimstatOptions({ is_tracking: 'on' });
});

test('top pages honor the existing Display titles preference @compat', async ({ page }) => {
  fixture();
  const id = Number(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$post=wp_insert_post(['post_title'=>'Dashboard title preference fixture','post_status'=>'publish']);
wp_slimstat::$wpdb->update($GLOBALS['wpdb']->prefix.'slim_stats',['content_id'=>$post],['resource'=>'/insight-page-0']);
echo $post;
`));
  try {
    await setSlimstatOptions({ convert_resource_urls_to_titles: 'on' });
    await openWidget(page);
    await expect(page.locator(widget + ' .slimstat-insight__pages')).toContainText('Dashboard title preference fixture');
    await setSlimstatOptions({ convert_resource_urls_to_titles: 'no' });
    await openWidget(page);
    await expect(page.locator(widget + ' .slimstat-insight__pages')).toContainText('/insight-page-0');
    await expect(page.locator(widget + ' .slimstat-insight__pages')).not.toContainText('Dashboard title preference fixture');
  } finally {
    runWordPressFixture(`<?php wp_delete_post(${id}, true);`);
  }
});

test('license entitlement selects a real Pro chart or the Free-only preview @compat', async ({ page }) => {
  fixture();
  const license = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'e2e_license', state: 'valid' } });
  const state = (await license.json()).data.state;
  await openWidget(page);
  if (state === 'no-pro') {
    await expect(page.locator(widget)).toContainText('Pro feature preview, not your data');
    await expect(page.locator(widget).locator('.slimstat-insight__chart')).toHaveCount(0);
    return;
  }
  expect(state).toBe('valid');
  await expect(page.locator(widget)).toContainText('Visitors online, last 30 minutes');
  await expect(page.locator(widget).locator('.slimstat-insight__pro')).toHaveCount(0);
  await page.locator(widget).getByText('View chart data', { exact: true }).click();
  await expect(page.locator(widget).locator('details tbody tr')).toHaveCount(30);
});

test('zero yesterday does not invent a percentage @compat', async ({ page }) => {
  fixture(1, 0);
  await openWidget(page);
  await expect(page.locator(widget)).toContainText('Top pages today');
  await expect(page.locator(widget).locator('.slimstat-insight__metrics small')).toHaveCount(0);
  await expect(page.locator(widget)).toContainText('No pageviews were recorded yesterday.');
  await expect(page.locator(widget + ' .slimstat-insight__pages li > span')).toHaveText('1 pageview');
});

test('cached totals do not inherit an unrelated earlier database error @compat', async ({ page }) => {
  fixture();
  await openWidget(page);
  await expect(page.locator(widget)).toContainText('Top pages today');
  const nonce = (await page.locator(widget + ' .slimstat-insight[data-action]').getAttribute('data-nonce'))!;
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$code = <<<'PHP'
<?php
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING || DB_NAME !== 'tests-wordpress') return;
add_action('wp_ajax_slimstat_dashboard_insights', function () {
    wp_slimstat_admin::adminbar_today_stats(true);
    wp_slimstat::$wpdb->last_error = 'Unrelated prior plugin error';
}, 1);
PHP;
if (false === file_put_contents(WPMU_PLUGIN_DIR . '/e2e-insights-stale-error.php', $code)) throw new RuntimeException('Cannot install fixture');
`);
  try {
    const response = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_dashboard_insights', security: nonce } });
    expect(response.status()).toBe(200);
    expect((await response.json()).data.html).toContain('Top pages today');
  } finally {
    runWordPressFixture(`<?php if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required'); unlink(WPMU_PLUGIN_DIR . '/e2e-insights-stale-error.php');`);
  }
});

test('default Dashboard starts with SlimStat and preserves a saved widget order @compat', async ({ page }) => {
  fixture();
  try {
    await openWidget(page);
    await expect(page.locator('#normal-sortables > .postbox').first()).toHaveAttribute('id', 'slimstat_dashboard_insights');
    const otherWidgets = await page.locator('#normal-sortables > .postbox').evaluateAll(boxes =>
      boxes.map(box => box.id).filter(id => !['dashboard_right_now', 'slimstat_dashboard_insights'].includes(id)));
    const nonce = await page.locator('#meta-box-order-nonce').inputValue();
    const saved = await page.request.post('/wp-admin/admin-ajax.php', { form: {
      action: 'meta-box-order', _ajax_nonce: nonce, page: 'dashboard', page_columns: '0',
      'order[normal]': ['dashboard_right_now', 'slimstat_dashboard_insights', ...otherWidgets].join(','),
    } });
    expect(saved.ok()).toBeTruthy();
    await page.reload();
    await expect(page.locator('#normal-sortables > .postbox').first()).toHaveAttribute('id', 'dashboard_right_now');
    await expect(page.locator('#normal-sortables > .postbox').nth(1)).toHaveAttribute('id', 'slimstat_dashboard_insights');
  } finally {
    runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$user = get_user_by('login', '${ADMIN_USER}');
delete_user_meta($user->ID, 'meta-box-order_dashboard');
`);
  }
});

test('Screen Options persists hiding and a hidden widget makes no data request @compat', async ({ page }) => {
  fixture();
  await openWidget(page);
  await expect(page.locator(widget)).toContainText('Top pages today');
  await page.getByRole('button', { name: 'Screen Options' }).click();
  await Promise.all([
    page.waitForResponse(response => new URLSearchParams(response.request().postData() || '').get('action') === 'closed-postboxes'),
    page.locator('#slimstat_dashboard_insights-hide').uncheck(),
  ]);
  await expect(page.locator(widget)).toBeHidden();
  let requests = 0;
  page.on('request', request => { if (new URLSearchParams(request.postData() || '').get('action') === 'slimstat_dashboard_insights') requests++; });
  await page.reload();
  await expect(page.locator(widget)).toBeHidden();
  await page.waitForTimeout(1200);
  expect(requests).toBe(0);
  await page.getByRole('button', { name: 'Screen Options' }).click();
  await page.locator('#slimstat_dashboard_insights-hide').check();
  await page.locator(widget).scrollIntoViewIfNeeded();
  await expect(page.locator(widget)).toContainText('Top pages today');
});

test('placement opt-out and invalid nonce prevent access @compat', async ({ page }) => {
  await openWidget(page);
  const nonce = (await page.locator(widget + ' .slimstat-insight[data-action]').getAttribute('data-nonce'))!;
  expect((await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_dashboard_insights', security: 'invalid' } })).status()).toBe(403);
  await setSlimstatOptions({ dashboard_summary: 'no' });
  expect((await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_dashboard_insights', security: nonce } })).status()).toBe(403);
  await page.reload();
  await expect(page.locator(widget)).toHaveCount(0);
  await setSlimstatOptions({ dashboard_summary: 'on' });
});

test('failed loading can be retried and mobile text stays within the widget @compat', async ({ page }) => {
  fixture();
  await page.route('**/admin-ajax.php', async route => {
    if (new URLSearchParams(route.request().postData() || '').get('action') === 'slimstat_dashboard_insights') await route.fulfill({ status: 503, body: '' });
    else await route.continue();
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await openWidget(page);
  const panel = page.locator(widget);
  await expect(panel.locator('.slimstat-insight__error')).toBeVisible();
  await page.unroute('**/admin-ajax.php');
  await panel.getByRole('button', { name: 'Retry' }).click();
  await expect(panel).toContainText('Top pages today');
  expect(await panel.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
});


test('query-string drilldowns survive real WordPress URL serialization @compat', async () => {
  const resource = '/?p=42&name=a+b%26c&&&ip equals secret';
  const encoded = Buffer.from(resource).toString('base64');
  const url = runWordPressFixture(`<?php echo SlimStat\\Services\\Admin\\DashboardWidget::reportUrl(base64_decode('${encoded}'));`);
  const parsed = new URL(url);
  expect(parsed.searchParams.get('fs[resource]')).toBe('equals ' + resource);
  expect(parsed.searchParams.get('fs[ip]')).toBeNull();
});

test('zero today retains yesterday comparison and the report destination @compat', async ({ page }) => {
  fixture(0, 4);
  await openWidget(page);
  await expect(page.locator(widget).locator('.slimstat-insight__metrics strong')).toHaveText(['0', '0']);
  await expect(page.locator(widget).locator('.slimstat-insight__metrics small')).toHaveText(['-100.0% vs. yesterday', '-100.0% vs. yesterday']);
  await expect(page.locator(widget)).toContainText('online now');
  await expect(page.locator(widget).getByRole('link', { name:'Open Overview', exact:true })).toBeVisible();
  await expect(page.locator(widget).locator('.slimstat-insight__pro')).toHaveCount(0);
});

test('a slow first request does not skip every second minute refresh @compat', async ({ page }) => {
  fixture();
  await page.clock.install();
  let requests = 0;
  await page.route('**/admin-ajax.php', async route => {
    if (route.request().postData()?.includes('action=slimstat_dashboard_insights')) {
      requests++;
      if (requests === 1) await page.clock.runFor(500);
    }
    await route.continue();
  });
  await openWidget(page);
  await expect(page.locator(widget)).toContainText('Top pages today');
  await page.clock.runFor(60000);
  await expect.poll(() => requests).toBe(2);
  await expect(page.locator(widget).locator('[aria-busy]')).toHaveAttribute('aria-busy', 'false');
  await page.clock.runFor(60000);
  await expect.poll(() => requests).toBe(3);
});

test('a wall clock stepping back does not stop the minute refresh @compat', async ({ page }) => {
  fixture();
  await page.clock.install();
  let requests = 0;
  page.on('request', request => {
    if (new URLSearchParams(request.postData() || '').get('action') === 'slimstat_dashboard_insights') requests++;
  });
  await openWidget(page);
  await expect(page.locator(widget)).toContainText('Top pages today');
  await expect(page.locator(widget).locator('[aria-busy]')).toHaveAttribute('aria-busy', 'false');
  // NTP sync or early timer rounding: Date.now() lags the monotonic timer that schedules the refresh.
  await page.clock.setSystemTime(await page.evaluate(() => Date.now() - 5000));
  await page.clock.runFor(60000);
  await expect.poll(() => requests).toBe(2);
});

test('scrolling back resumes refresh without IntersectionObserver @compat', async ({ page }) => {
  fixture();
  await page.addInitScript(() => { window.IntersectionObserver = undefined as any; });
  await page.clock.install();
  let requests = 0;
  page.on('request', request => {
    if (new URLSearchParams(request.postData() || '').get('action') === 'slimstat_dashboard_insights') requests++;
  });
  await openWidget(page);
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(page.locator(widget)).toContainText('Top pages today');
  await page.locator(widget).evaluate(el => { (el as HTMLElement).style.marginTop = '200vh'; window.scrollTo(0, 0); });
  await expect(page.locator(widget)).not.toBeInViewport();
  await page.clock.runFor(60000);
  expect(requests).toBe(1);
  await page.locator(widget).scrollIntoViewIfNeeded();
  await expect.poll(() => requests).toBe(2);
  await expect(page.locator(widget).locator('[aria-busy]')).toHaveAttribute('aria-busy', 'false');
  await page.clock.runFor(60000);
  await expect.poll(() => requests).toBe(3);
});


test('the summary does not depend on an unused Pro referrals query @compat', async ({ page }) => {
  await page.request.post('/wp-admin/admin-ajax.php', { form:{action:'e2e_license',state:'valid'} });
  fixture();
  await openWidget(page);
  const nonce = (await page.locator(widget+' .slimstat-insight[data-action]').getAttribute('data-nonce'))!;
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$code = <<<'PHP'
<?php
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING || DB_NAME !== 'tests-wordpress') return;
add_filter('query', static function ($sql) {
 return ($_POST['action'] ?? '')==='slimstat_dashboard_insights' && strpos($sql,'AS referrals_today')!==false ? 'SELECT * FROM slimstat_intentionally_missing_referrals' : $sql;
});
PHP;
file_put_contents(WPMU_PLUGIN_DIR.'/placements-replay.php',$code);
$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'"); wp_cache_flush();
`);
  try {
    const response = await page.request.post('/wp-admin/admin-ajax.php', { form:{action:'slimstat_dashboard_insights',security:nonce} });
    expect(response.status()).toBe(200);
    expect((await response.json()).data.html).toContain('Top pages today');
  } finally {
    runWordPressFixture(`<?php @unlink(WPMU_PLUGIN_DIR.'/placements-replay.php');`);
  }
});


test('locked and unverifiable licenses offer recovery beside the Free stats @compat', async ({ page }) => {
  await requireProBooted(page);
  fixture();
  try {
    await setSlimstatOptions({ display_notifications: 'no' });
    for (const [state, label] of [['none', 'Activate license'], ['invalid', 'Open License settings'], ['unreachable', 'Open License settings']] as const) {
      expect(await setProLicense(page, state)).toBe(state === 'unreachable' ? 'unverified' : state);
      await openWidget(page);
      const panel = page.locator(widget);
      await expect(panel.locator('.slimstat-insight__metrics strong')).toHaveText(['3', '6']);
      await expect(panel.locator('.slimstat-insight__recovery').getByRole('link', { name: label })).toHaveAttribute('href', /page=slimconfig&tab=8$/);
      await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(0);
    }
  } finally {
    await setProLicense(page, 'valid');
    await setSlimstatOptions({ display_notifications: 'on' });
  }
});

test('new insight previews keep context, recover from dismissal failure and retain stats after hiding @compat', async ({ page }) => {
  const saved = runWordPressFixture(`<?php
$user=get_user_by('login','${ADMIN_USER}'); $key='slimstat_notice_dismissals_'.get_current_blog_id();
echo wp_json_encode(['plugins'=>get_option('active_plugins'), 'meta'=>get_user_meta($user->ID,$key,true), 'placement'=>get_user_meta($user->ID,$key.'_insight-dashboard-home',true)]);
deactivate_plugins('wp-slimstat-pro/wp-slimstat-pro.php'); delete_user_meta($user->ID,$key); delete_user_meta($user->ID,$key.'_insight-dashboard-home');
`);
  try {
    await setSlimstatOptions({ display_notifications: 'on' });
    fixture();
    await openWidget(page);
    const panel = page.locator(widget);
    const installed = runWordPressFixture("<?php echo (int) file_exists(WP_PLUGIN_DIR.'/wp-slimstat-pro/wp-slimstat-pro.php');");
    if (installed === '1') {
      await expect(panel.getByRole('link', { name: 'Activate Pro', exact: true })).toHaveAttribute('href', /plugins.php$/);
      await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(0);
      return;
    }
    const invitation = panel.getByRole('link', { name: 'See the Pro live chart' });
    await invitation.click();
    await expect(page).toHaveURL(/page=slimpro.*utm_content=dashboard-home#ss-pro-dashboard-home$/);
    const section = page.locator('#ss-pro-dashboard-home');
    await expect(section.getByRole('heading', { name: 'Live activity on your Dashboard' })).toBeVisible();
    await expect(section).toContainText('Illustrative example, not your data');
    const purchase = new URL((await section.getByRole('link', { name: /Get Pro for these insights/ }).getAttribute('href'))!);
    expect(purchase.searchParams.get('utm_content')).toBe('dashboard-home');
    expect(purchase.searchParams.get('utm_campaign')).toBe('admin-insights');
    for (const width of [390, 1280]) {
      await page.setViewportSize({ width, height: 900 });
      for (const dir of ['ltr', 'rtl']) {
        await page.evaluate(d => { document.documentElement.dir=d; }, dir);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth+1)).toBe(true);
      }
    }
    await page.clock.install();
    await openWidget(page);
    await page.route('**/admin-ajax.php', route => route.request().postData()?.includes('action=slimstat_dismiss_notice') ? route.fulfill({ status: 500, body: '{}' }) : route.continue());
    await panel.getByRole('button', { name: 'Hide Pro preview' }).click();
    await expect(panel).toContainText('Could not save dismissal. Try again.');
    await expect(panel.getByRole('button', { name: 'Hide Pro preview' })).toBeEnabled();
    await page.unroute('**/admin-ajax.php');
    await panel.getByRole('button', { name: 'Hide Pro preview' }).focus();
    await page.keyboard.press('Enter');
    await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(0);
    await expect(panel.locator('.slimstat-insight__metrics strong')).toHaveText(['3', '6']);
    fixture(8);
    const afterDismiss = page.waitForResponse(response => response.request().postData()?.includes('action=slimstat_dashboard_insights') === true);
    await page.clock.runFor(60000);
    expect((await afterDismiss).ok()).toBe(true);
    await expect(panel.locator('.slimstat-insight__metrics strong')).toHaveText(['3', '8']);
    await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(0);
    await openWidget(page);
    await expect(panel.locator('.slimstat-insight__metrics strong')).toHaveText(['3', '8']);
    await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(0);
    const refreshed = page.waitForResponse(response => response.request().postData()?.includes('action=slimstat_dashboard_insights') === true);
    await page.clock.runFor(60000);
    expect((await refreshed).ok()).toBe(true);
    await expect(panel.locator('.slimstat-insight__metrics strong')).toHaveText(['3', '8']);
    await expect(panel.locator('.slimstat-insight__pro')).toHaveCount(0);
    const records=JSON.parse(runWordPressFixture(`<?php $u=get_user_by('login','${ADMIN_USER}'); echo wp_json_encode(get_user_meta($u->ID,'slimstat_notice_dismissals_'.get_current_blog_id().'_insight-dashboard-home',true));`));
    expect(records.until).toBe(0);
    expect(records.stamp).toMatch(/^[a-f0-9]{64}$/);
  } finally {
    runWordPressFixture(`<?php $v=json_decode(base64_decode('${Buffer.from(saved).toString('base64')}'),true); $u=get_user_by('login','${ADMIN_USER}');update_option('active_plugins',$v['plugins']);update_user_meta($u->ID,'slimstat_notice_dismissals_'.get_current_blog_id(),$v['meta']);$k='slimstat_notice_dismissals_'.get_current_blog_id().'_insight-dashboard-home';if ($v['placement']) update_user_meta($u->ID,$k,$v['placement']);else delete_user_meta($u->ID,$k);`);
  }
});
