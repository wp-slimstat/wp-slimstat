import { test, expect, type Page } from '@playwright/test';
import { ADMIN_USER } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption } from './helpers/setup';

let postId: number;
let draftId: number;
let resource: string;
let statIds: number[] = [];
let readinessKey: string;
const panel = '.slimstat-insight[data-action="slimstat_post_insights"]';

async function openPost(page: Page, id = postId) {
	await page.addLocatorHandler(page.getByRole('dialog', { name: /Welcome to the (block )?editor/ }), async dialog => {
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
  await snapshotOption('permalink_structure');
  await snapshotOption('rewrite_rules');
  await snapshotOption('slimstat_e2e_license_state');
  await snapshotOption('slimstat_pro_license_verdict');
  readinessKey = runWordPressFixture('<?php echo SlimStat\\Tracker\\Acquisition::readinessKey();');
  await snapshotOption(readinessKey);
  await setSlimstatOptions({ is_tracking: 'on', editor_insights: 'on', ignore_content_types: '', ignore_resources: '', track_admin_pages: 'no' });
  const data = runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') { throw new RuntimeException('Disposable tests-wordpress required'); }
$GLOBALS['wp_rewrite']->set_permalink_structure('/%postname%/');
flush_rewrite_rules(false);
$user = get_user_by('login', '${ADMIN_USER}');
$post = wp_insert_post(['post_title' => 'A useful analytics guide', 'post_name' => 'placement-editor-fixture', 'post_status' => 'publish', 'post_author' => $user->ID], true);
$draft = wp_insert_post(['post_title' => 'Placement draft', 'post_status' => 'draft', 'post_author' => $user->ID], true);
if (is_wp_error($post) || is_wp_error($draft)) { throw new RuntimeException('Post fixture failed'); }
$fixed = wp_slimstat::now();
$clock = '<?php if (!defined("SLIMSTAT_E2E_TESTING") || !SLIMSTAT_E2E_TESTING || DB_NAME !== "tests-wordpress") return; add_filter("pre_option_gmt_offset", static function() { return (' . $fixed . '-time())/HOUR_IN_SECONDS; });';
file_put_contents(WPMU_PLUGIN_DIR.'/placements-clock.php', $clock);
require WPMU_PLUGIN_DIR.'/placements-clock.php';
$table = $GLOBALS['wpdb']->prefix . 'slim_stats'; $db = wp_slimstat::$wpdb; $today = strtotime('today', wp_slimstat::now());
$url = wp_parse_url(get_permalink($post));
$resource = esc_url_raw(SlimStat\\Tracker\\Utils::normalizeResourceParameters(SlimStat\\Tracker\\Processor::sanitizeResource($url['path'] . (empty($url['query']) ? '' : '?' . $url['query']))));
$stat_ids=[];
if (false === $db->delete($table, ['resource' => $resource])) throw new RuntimeException('Stats cleanup failed');
for ($i = 0; $i < 10; $i++) {
  $dt = $i < 4 ? $today : $today - DAY_IN_SECONDS;
  if (false === $db->insert($table, ['dt'=>$dt, 'dt_out'=>$dt+45, 'visit_id'=>400+$i, 'resource'=>$resource, 'content_id'=>$post, 'content_type'=>'post', 'author'=>$user->user_login, 'traffic_source'=>$i<7?'Google':'Newsletter', 'traffic_channel'=>'organic', 'browser_type'=>0])) throw new RuntimeException('Stats fixture failed: ' . $db->last_error);
  $stat_ids[]=$db->insert_id;
}
update_option(SlimStat\\Tracker\\Acquisition::readinessKey(), '1', false);
$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'"); wp_cache_flush();
echo wp_json_encode([$post,$draft,$resource,$stat_ids]);
`);
  [postId, draftId, resource, statIds] = JSON.parse(data);
});

test.afterAll(async () => {
  const errors: unknown[] = [];
  try { runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
foreach ([${statIds.join(',')}] as $id) wp_slimstat::$wpdb->delete($GLOBALS['wpdb']->prefix.'slim_stats',['id'=>$id]);
if (${postId || 0}) wp_delete_post(${postId || 0}, true);
if (${draftId || 0}) wp_delete_post(${draftId || 0}, true);
@unlink(WPMU_PLUGIN_DIR . '/placements-classic.php');
@unlink(WPMU_PLUGIN_DIR . '/placements-clock.php');
`); } catch (error) { errors.push(error); }
  for (const restore of [restoreSlimstatOptions, () => restoreOption('permalink_structure'), () => restoreOption('rewrite_rules'), () => restoreOption('slimstat_e2e_license_state'),
    () => restoreOption('slimstat_pro_license_verdict'), async () => { if (readinessKey) await restoreOption(readinessKey); }, closeDb]) {
    try { await restore(); } catch (error) { errors.push(error); }
  }
  if (errors.length) throw new AggregateError(errors, 'Editor fixture cleanup failed');
});

test('FREE editor provides exact current-URL metrics and one contextual preview @compat', async ({ page }) => {
  const state = (await (await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'e2e_license', state: 'invalid' } })).json()).data.state;
  await openPost(page);
  await expect(page.locator(panel)).toContainText('Main source, last 28 days: Google (70% of pageviews)');
  await expect(page.locator(panel).locator('.slimstat-insight__metrics strong')).toHaveText(['4', '10']);
  await expect(page.locator(panel).locator('.slimstat-insight__pro')).toHaveCount(state === 'no-pro' ? 1 : 0);
  await expect(page.locator(panel)).toContainText('Earlier URLs and query-string variants are not included');
  const url = new URL((await page.locator(panel).getByRole('link', { name: 'Full report for this post' }).getAttribute('href'))!);
  expect(url.searchParams.get('fs[resource]')).toMatch(/^matches \(\?-i\)\^.*\$$/);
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

test('privately published posts retain their recorded metrics for authorized editors @compat', async ({ page }) => {
  runWordPressFixture(`<?php wp_update_post(['ID'=>${postId},'post_status'=>'private']);`);
  try {
    await openPost(page);
    await expect(page.locator(panel).locator('.slimstat-insight__metrics strong')).toHaveText(['4', '10']);
    await expect(page.locator(panel)).not.toContainText('Stats appear after you publish');
    expect(await page.evaluate(() => (window as any).slimstatEditorInsights.published)).toBeTruthy();
  } finally {
    runWordPressFixture(`<?php wp_update_post(['ID'=>${postId},'post_status'=>'publish']);`);
  }
});

test('licensed chart has 28 days and measured time; Free-only retains its preview @compat', async ({ page }) => {
  const license = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'e2e_license', state: 'valid' } });
  const state = (await license.json()).data.state;
  await openPost(page);
  if (state === 'no-pro') {
    await expect(page.getByRole('link', { name: 'Explore Pro page insights', exact: true })).toHaveAttribute('href', /page=slimpro.*utm_content=post-editor#ss-pro-post-editor$/);
    await expect(page.locator(panel)).toContainText('Pro feature preview, not your data');
    await page.getByRole('link', { name: 'Explore Pro page insights', exact: true }).click();
    const section = page.locator('#ss-pro-post-editor');
    await expect(section.getByRole('heading', { name: 'Page insights while you edit' })).toBeVisible();
    await expect(section.getByRole('link', { name: /Get Pro for these insights/ })).toHaveAttribute('href', /utm_campaign=admin-insights&utm_content=post-editor$/);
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
  expect(new URL((await live.getAttribute('href'))!).searchParams.get('fs[content_id]')).toBe('equals ' + draftId);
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
  const slug = runWordPressFixture(`<?php echo get_post_field('post_name', ${postId});`);
  try {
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
  } finally {
    const encodedSlug = Buffer.from(slug).toString('base64');
    runWordPressFixture(`<?php wp_update_post(['ID'=>${postId},'post_name'=>base64_decode('${encodedSlug}')]);`);
  }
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


test('encoded permalinks match tracker storage and preserve the full report filter @compat', async ({ page }) => {
  const uri = '/journal/caf%C3%A9/?edition=a%20b&variant=a%2Bb';
  const encoded = Buffer.from(uri).toString('base64');
  const fixtureData = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$uri=base64_decode('${encoded}');
$r=SlimStat\\Tracker\\Storage::insertRow(['dt'=>wp_slimstat::now(),'visit_id'=>${postId}*100000+91,'resource'=>SlimStat\\Tracker\\Processor::sanitizeResource($uri),'content_id'=>${postId},'browser_type'=>0,'traffic_source'=>'Google'], $GLOBALS['wpdb']->prefix.'slim_stats');
if ($r->state() !== SlimStat\\Tracker\\WriteResult::STORED) throw new RuntimeException('Fixture insert failed');
$stored=wp_slimstat::$wpdb->get_var(wp_slimstat::$wpdb->prepare('SELECT resource FROM '.$GLOBALS['wpdb']->prefix.'slim_stats WHERE id=%d',$r->id()));
$code='<?php if (!defined("SLIMSTAT_E2E_TESTING") || !SLIMSTAT_E2E_TESTING || DB_NAME !== "tests-wordpress") return; add_filter("post_link", static function($url,$post) { return $post->ID === ${postId} ? home_url(base64_decode("${encoded}"))."#overview" : $url; },10,2);';
file_put_contents(WPMU_PLUGIN_DIR.'/placements-replay.php',$code);
$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'"); wp_cache_flush();
echo wp_json_encode([$r->id(),$stored,SlimStat\\Services\\Admin\\PostStats::resource(home_url($uri).'#overview')]);
`));
  const [id, stored, canonical] = fixtureData;
  try {
    expect(stored).toBe('/journal/caf%c3%a9/?edition=a%20b&variant=a+b');
    expect(canonical).toBe(stored);
    await openPost(page);
    await expect(page.locator(panel).locator('.slimstat-insight__metrics strong')).toHaveText(['1', '1']);
    const url = new URL((await page.locator(panel).getByRole('link', { name:'Full report for this post' }).getAttribute('href'))!);
    expect(url.searchParams.get('fs[resource]')).toMatch(/^matches \(\?-i\)\^.*\$$/);
    const live = new URL(await page.evaluate(() => (window as any).slimstatEditorInsights.liveUrl));
    expect(live.searchParams.get('fs[content_id]')).toBe('equals ' + postId);
  } finally {
    runWordPressFixture(`<?php @unlink(WPMU_PLUGIN_DIR.'/placements-replay.php'); wp_slimstat::$wpdb->delete($GLOBALS['wpdb']->prefix.'slim_stats',['id'=>${id}]);`);
  }
});

test('daily totals and source share use the same snapshot during an incoming pageview @compat', async ({ page }) => {
  const encoded = Buffer.from(resource).toString('base64');
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$code = <<<'PHP'
<?php
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING || DB_NAME !== 'tests-wordpress') return;
add_filter('query', static function ($sql) {
 static $inserted=false;
 if (!$inserted && ($_POST['action'] ?? '')==='slimstat_post_insights' && strpos($sql,'GROUP BY source')!==false) {
  $inserted=true;
  wp_slimstat::$wpdb->insert($GLOBALS['wpdb']->prefix.'slim_stats',['dt'=>wp_slimstat::now(),'visit_id'=>${postId}*100000+92,'resource'=>base64_decode('${encoded}'),'content_id'=>${postId},'browser_type'=>0,'traffic_source'=>'Google']);
 }
 return $sql;
});
PHP;
file_put_contents(WPMU_PLUGIN_DIR.'/placements-replay.php',$code);
$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'"); wp_cache_flush();
`);
  try {
    await openPost(page);
    await expect(page.locator(panel).locator('.slimstat-insight__metrics strong')).toHaveText(['5', '11']);
    await expect(page.locator(panel)).toContainText('Google (73% of pageviews)');
  } finally {
    runWordPressFixture(`<?php @unlink(WPMU_PLUGIN_DIR.'/placements-replay.php'); wp_slimstat::$wpdb->delete($GLOBALS['wpdb']->prefix.'slim_stats',['resource'=>base64_decode('${encoded}'),'visit_id'=>${postId}*100000+92]); $GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat%'"); wp_cache_flush();`);
  }
});
