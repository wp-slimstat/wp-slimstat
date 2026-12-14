import { test, expect, type Page } from '@playwright/test';
import { ADMIN_USER } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions } from './helpers/setup';

let postId: number;
let draftId: number;
let resource: string;
const panel = '.slimstat-insight[data-action="slimstat_post_insights"]';

async function openPost(page: Page, id = postId) {
	await page.addLocatorHandler(page.getByRole('dialog', { name: /Welcome to the editor/ }), async dialog => {
		await dialog.getByRole('button', { name: 'Close', exact: true }).click();
	});
  await page.goto(`/wp-admin/post.php?post=${id}&action=edit`);
  const button = page.getByRole('button', { name: 'This post’s stats', exact: true });
  await expect(button).toBeVisible();
  if (await button.getAttribute('aria-expanded') !== 'true') await button.click();
  await page.locator(panel).scrollIntoViewIfNeeded();
  await expect(page.locator(panel)).toBeVisible();
}

test.beforeAll(async () => {
  await snapshotSlimstatOptions();
  await setSlimstatOptions({ is_tracking: 'on', editor_insights: 'on', ignore_content_types: '', ignore_resources: '', track_admin_pages: 'no' });
  const data = runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') { throw new RuntimeException('Disposable tests-wordpress required'); }
$user = get_user_by('login', '${ADMIN_USER}');
$post = wp_insert_post(['post_title' => 'A useful analytics guide', 'post_name' => 'placement-editor-fixture', 'post_status' => 'publish', 'post_author' => $user->ID], true);
$draft = wp_insert_post(['post_title' => 'Placement draft', 'post_status' => 'draft', 'post_author' => $user->ID], true);
if (is_wp_error($post) || is_wp_error($draft)) { throw new RuntimeException('Post fixture failed'); }
$table = $GLOBALS['wpdb']->prefix . 'slim_stats'; $db = wp_slimstat::$wpdb; $today = strtotime('today', wp_slimstat::now());
$resource = SlimStat\\Services\\Admin\\PostStats::resource(get_permalink($post));
if (false === $db->delete($table, ['resource' => $resource])) throw new RuntimeException('Stats cleanup failed');
for ($i = 0; $i < 10; $i++) {
  $dt = $i < 4 ? $today + 10 : $today - DAY_IN_SECONDS + 10;
  if (false === $db->insert($table, ['dt'=>$dt, 'dt_out'=>$dt+45, 'visit_id'=>400+$i, 'resource'=>$resource, 'content_id'=>$post, 'content_type'=>'post', 'author'=>$user->user_login, 'traffic_source'=>$i<7?'Google':'Newsletter', 'traffic_channel'=>'organic', 'browser_type'=>0])) throw new RuntimeException('Stats fixture failed: ' . $db->last_error);
}
update_option(SlimStat\\Tracker\\Acquisition::readinessKey(), '1', false);
$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'"); wp_cache_flush();
echo wp_json_encode([$post,$draft,$resource]);
`);
  [postId, draftId, resource] = JSON.parse(data);
});

test.afterAll(async () => {
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
if (${postId || 0}) wp_delete_post(${postId || 0}, true);
if (${draftId || 0}) wp_delete_post(${draftId || 0}, true);
@unlink(WPMU_PLUGIN_DIR . '/placements-classic.php');
`);
  await restoreSlimstatOptions();
  await closeDb();
});

test('FREE editor provides exact current-URL metrics and one contextual preview @compat', async ({ page }) => {
  const state = (await (await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'e2e_license', state: 'invalid' } })).json()).data.state;
  await openPost(page);
  await expect(page.locator(panel)).toContainText('Main source, last 28 days: Google (70% of pageviews)');
  await expect(page.locator(panel).locator('.slimstat-insight__metrics strong')).toHaveText(['4', '10']);
  await expect(page.locator(panel).locator('.slimstat-insight__pro')).toHaveCount(state === 'no-pro' ? 1 : 0);
  await expect(page.locator(panel)).toContainText('Earlier URLs and query-string variants are not included');
  const url = new URL((await page.locator(panel).getByRole('link', { name: 'Full report for this post' }).getAttribute('href'))!);
  expect(url.searchParams.get('fs[resource]')).toBe('equals ' + resource);
  expect(url.searchParams.get('fs[interval]')).toBe('equals -28');
});

test('draft and excluded types avoid irrelevant metrics and upgrade links @compat', async ({ page }) => {
  await openPost(page, draftId);
  await expect(page.locator(panel)).toContainText('Stats appear after you publish');
  await expect(page.locator(panel).locator('a')).toHaveCount(0);
  const nonce = (await page.locator(panel).getAttribute('data-nonce'))!;
  await setSlimstatOptions({ ignore_content_types: 'post' });
  expect((await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_post_insights', id: String(postId), security: nonce } })).status()).toBe(403);
  await page.reload();
  await expect(page.getByRole('button', { name: 'This post’s stats', exact: true })).toHaveCount(0);
  await setSlimstatOptions({ ignore_content_types: '' });
});

test('licensed chart has 28 days and measured time; Free-only retains its preview @compat', async ({ page }) => {
  const license = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'e2e_license', state: 'valid' } });
  const state = (await license.json()).data.state;
  await openPost(page);
  if (state === 'no-pro') {
    await expect(page.locator(panel)).toContainText('Pro feature preview, not your data');
    return;
  }
  expect(state).toBe('valid');
  await expect(page.locator(panel)).toContainText('Average measured time on page: 45 seconds');
  await expect(page.locator(panel).locator('.slimstat-insight__pro')).toHaveCount(0);
  await page.locator(panel).getByText('View chart data', { exact: true }).click();
  await expect(page.locator(panel).locator('details tbody tr')).toHaveCount(28);
});

test('the existing tracking switch shows an honest disabled state without an upsell @compat', async ({ page }) => {
  await setSlimstatOptions({ is_tracking: 'no' });
  try {
    await openPost(page);
    await expect(page.locator(panel)).toContainText('Tracking is turned off');
    await expect(page.locator(panel).locator('.slimstat-insight__pro')).toHaveCount(0);
    await expect(page.locator(panel).locator('.slimstat-insight__metrics')).toHaveCount(0);
  } finally {
    await setSlimstatOptions({ is_tracking: 'on' });
  }
});

test('placement opt-out and bad nonce deny requests @compat', async ({ page }) => {
  await openPost(page);
  const nonce = (await page.locator(panel).getAttribute('data-nonce'))!;
  expect((await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_post_insights', id: String(postId), security: 'invalid' } })).status()).toBe(403);
  await setSlimstatOptions({ editor_insights: 'no' });
  expect((await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_post_insights', id: String(postId), security: nonce } })).status()).toBe(403);
  await page.reload();
  await expect(page.getByRole('button', { name: 'This post’s stats', exact: true })).toHaveCount(0);
  await setSlimstatOptions({ editor_insights: 'on' });
});

test('first publication offers a live report, with an honest empty state and no repeated publish line @compat', async ({ page }) => {
  await openPost(page, draftId);
  await page.getByRole('button', { name: 'Publish', exact: true }).click();
  await page.locator('.editor-post-publish-panel').getByRole('button', { name: 'Publish', exact: true }).click();
  const live = page.getByRole('link', { name: 'Watch the first visitors to this post live' });
  await expect(live).toBeVisible();
  expect(new URL((await live.getAttribute('href'))!).searchParams.get('page')).toBe('slimview1');
  await openPost(page, draftId);
  await expect(page.locator(panel)).toContainText('No visits recorded for this URL in the last 28 days');
  await expect(page.locator(panel).locator('.slimstat-insight__pro')).toHaveCount(0);
  await expect(live).toHaveCount(0);
});

test('Classic Editor uses the same metrics in a native sidebar metabox @compat', async ({ page }) => {
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
file_put_contents(WPMU_PLUGIN_DIR . '/placements-classic.php', '<?php if (defined("SLIMSTAT_E2E_TESTING") && SLIMSTAT_E2E_TESTING) add_filter("use_block_editor_for_post", "__return_false");');
`);
  try {
    await page.goto(`/wp-admin/post.php?post=${postId}&action=edit`);
    await page.locator('#slimstat_post_insights').scrollIntoViewIfNeeded();
    await expect(page.locator('#side-sortables ' + panel)).toContainText('Main source, last 28 days: Google (70% of pageviews)');
  } finally {
    runWordPressFixture(`<?php unlink(WPMU_PLUGIN_DIR . '/placements-classic.php');`);
  }
});

test('saving a changed permalink refreshes the current-URL stats without reloading @compat', async ({ page }) => {
  await openPost(page);
  await expect(page.locator(panel).locator('.slimstat-insight__metrics strong')).toHaveText(['4', '10']);
  await page.evaluate(async () => {
    const editor = (window as any).wp.data.dispatch('core/editor');
    editor.editPost({ slug: 'placement-editor-new-url' });
    await editor.savePost();
  });
  // WordPress can scroll the settings sidebar after saving; off-screen panels stay deferred.
  await page.locator(panel).scrollIntoViewIfNeeded();
  await expect(page.locator(panel)).toContainText('No visits recorded for this URL in the last 28 days');
  await expect(page.locator(panel).locator('.slimstat-insight__metrics')).toHaveCount(0);
});

test('authors cannot retrieve another author’s post stats with a valid nonce @compat', async ({ browser }) => {
  const context = await browser.newContext({ storageState: 'tests/e2e/.auth/author.json' });
  try {
    const cookie = (await context.cookies()).find(value => value.name.startsWith('wordpress_logged_in_'))!;
    const encoded = Buffer.from(decodeURIComponent(cookie.value)).toString('base64');
    const nonce = runWordPressFixture(`<?php
$cookie=base64_decode('${encoded}'); $_COOKIE[LOGGED_IN_COOKIE]=$cookie;
$id=wp_validate_auth_cookie($cookie,'logged_in'); if (!$id) throw new RuntimeException('Invalid test session');
wp_set_current_user($id); echo wp_create_nonce('slimstat_post_insights');
`);
    const response = await context.request.post('/wp-admin/admin-ajax.php', { form: { action: 'slimstat_post_insights', security: nonce, id: String(postId) } });
    expect(response.status()).toBe(403);
    expect(await response.text()).not.toContain('Pageviews');
  } finally {
    await context.close();
  }
});
