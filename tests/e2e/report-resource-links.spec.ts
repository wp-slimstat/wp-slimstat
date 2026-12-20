import { test, expect } from '@playwright/test';
import { ADMIN_USER } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption } from './helpers/setup';

const marker = `resource-links-${Date.now()}`;
let ids: number[] = [];
const options = ['show_on_front', 'page_on_front', 'permalink_structure'];

test.beforeAll(async () => {
  await snapshotSlimstatOptions();
  for (const option of options) await snapshotOption(option);
  await setSlimstatOptions({ add_posts_column: 'on', posts_column_pageviews: 'on', posts_column_day_interval: '28', async_load: 'no', refresh_interval: '0' });
  ids = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
$ids = [];
foreach (['AAA Resource home', 'BBB Resource about', 'CCC Resource child'] as $i => $title) {
  $id = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>$title,'post_name'=>'${marker}-'.$i,'post_parent'=>$i === 2 ? $ids[1] : 0], true);
  if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
  $ids[] = $id;
}
update_option('show_on_front', 'page'); update_option('page_on_front', $ids[0]);
echo wp_json_encode($ids);
`));
});

test.afterAll(async () => {
  const errors: unknown[] = [];
  try { runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
wp_slimstat::$wpdb->delete($GLOBALS['wpdb']->prefix.'slim_stats', ['user_agent'=>'${marker}']);
foreach ([${ids.join(',')}] as $id) wp_delete_post($id, true);
`); } catch (error) { errors.push(error); }
  for (const restore of [...options.map(option => () => restoreOption(option)), restoreSlimstatOptions, closeDb]) {
    try { await restore(); } catch (error) { errors.push(error); }
  }
  if (errors.length) throw new AggregateError(errors, 'Resource-link fixture cleanup failed');
});

for (const pretty of [false, true]) {
  test(`@compat Posts/Pages counts and filters stay separate with ${pretty ? 'pretty' : 'plain'} permalinks (#457)`, async ({ page }) => {
    const result = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/index.php';
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/view/wp-slimstat-db.php';
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/view/wp-slimstat-reports.php';
wp_set_current_user(get_user_by('login', '${ADMIN_USER}')->ID);
$GLOBALS['wp_rewrite']->set_permalink_structure('${pretty ? '/%postname%/' : ''}');
$ids = [${ids.join(',')}];
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix.'slim_stats';
$db->delete($table, ['user_agent'=>'${marker}']);
foreach ($ids as $i => $id) {
  $parts = wp_parse_url(get_permalink($id));
  $resource = $parts['path'].(empty($parts['query']) ? '' : '?'.$parts['query']);
  foreach (['', (strpos($resource, '?') === false ? '?' : '&').'campaign=test', '#intro'] as $suffix) {
    for ($n = 0; $n <= $i; $n++) {
      if (false === $db->insert($table, ['resource'=>$resource.$suffix,'content_id'=>($i === 1 && $n === 1 ? 999998 : $id),'content_type'=>'page','dt'=>wp_slimstat::now()-60,'ip'=>'192.0.2.1','visit_id'=>700000+$i*10+$n,'user_agent'=>'${marker}'])) throw new RuntimeException($db->last_error);
    }
  }
}
// An unlisted plain permalink must not count as a front-page visit.
$db->insert($table, ['resource'=>'/?page_id=999999','content_id'=>999999,'dt'=>wp_slimstat::now()-60,'user_agent'=>'${marker}']);
$_REQUEST['fs'] = ['user_agent'=>'equals ${marker}'];
$counts = []; $uniques = [];
$data = new ReflectionProperty('wp_slimstat_admin', 'data_for_column');
$data->setAccessible(true);
foreach ([$ids, array_reverse($ids)] as $order) {
  $GLOBALS['wp_query']->posts = array_map('get_post', $order);
  $data->setValue(null, []);
  wp_slimstat_admin::init_data_for_column();
  $counts[] = array_map(static function ($id) use ($data) { return (int) $data->getValue()['count'][$id]; }, $ids);
  wp_slimstat::$settings['posts_column_pageviews'] = 'no';
  wp_slimstat_admin::init_data_for_column();
  $uniques[] = array_map(static function ($id) use ($data) { return (int) $data->getValue()['count'][$id]; }, $ids);
  wp_slimstat::$settings['posts_column_pageviews'] = 'on';
}
echo wp_json_encode(['counts'=>$counts, 'uniques'=>$uniques]);
`));
    expect(result.counts).toEqual([[3, 6, 9], [3, 6, 9]]);
    expect(result.uniques).toEqual([[1, 1, 1], [1, 1, 1]]);
    for (const order of ['asc', 'desc']) {
      const params = new URLSearchParams({ post_type: 'page', orderby: 'title', order, 'fs[user_agent]': `equals ${marker}` });
      await page.goto('/wp-admin/edit.php?' + params);
      for (const [i, id] of ids.entries()) {
        const link = page.locator(`#post-${id} .column-wp-slimstat a`).first();
        await expect(link).toHaveText(String((i + 1) * 3));
        const url = new URL((await link.getAttribute('href'))!);
        expect(url.searchParams.get('fs[resource]')).toMatch(/^matches \(\?-i\)\^/);
        if (i === 0) expect(url.searchParams.get('fs[content_id]')).toBe(`equals ${id}`);
      }
    }
    const link = page.locator(`#post-${ids[1]} .column-wp-slimstat a`).first();
    const target = new URL((await link.getAttribute('href'))!);
    // Execute the exact rendered report filters against the real database.
    const filters = Buffer.from(JSON.stringify(Object.fromEntries([...target.searchParams].filter(([key]) => key.startsWith('fs[')).map(([key, value]) => [key.slice(3, -1), value])))).toString('base64');
    const count = runWordPressFixture(`<?php
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/view/wp-slimstat-db.php';
// The CLI replay must use the same identity as the authenticated browser.
wp_set_current_user(get_user_by('login', '${ADMIN_USER}')->ID);
$_REQUEST['fs'] = wp_slash(json_decode(base64_decode('${filters}'), true));
wp_slimstat_db::init(); echo wp_slimstat_db::count_records();
`);
    expect(Number(count)).toBe(6);
  });

  test(`@compat Posts/Pages aggregate all variants and deduplicate IPs with ${pretty ? 'pretty' : 'plain'} permalinks`, async ({ page }) => {
    const result = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/index.php';
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/view/wp-slimstat-db.php';
wp_set_current_user(get_user_by('login', '${ADMIN_USER}')->ID);
$GLOBALS['wp_rewrite']->set_permalink_structure('${pretty ? '/%postname%/' : ''}');
$ids = [${ids.join(',')}];
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix.'slim_stats';
$db->delete($table, ['user_agent'=>'${marker}']);
foreach ($ids as $id) {
  $parts = wp_parse_url(get_permalink($id));
  $resource = $parts['path'].(empty($parts['query']) ? '' : '?'.$parts['query']);
  $separator = strpos($resource, '?') === false ? '?' : '&';
  for ($variant = 0; $variant < 201; $variant++) {
    $row = ['resource'=>$resource.$separator.'campaign='.$variant,'content_id'=>$id,'content_type'=>'page','dt'=>wp_slimstat::now()-60,'ip'=>'192.0.2.'.(1+$variant%2),'user_agent'=>'${marker}'];
    if (false === $db->insert($table, $row)) throw new RuntimeException($db->last_error);
  }
  // Matching remains case-sensitive, and the static home page still requires its content ID.
  $row['resource'] = $resource.$separator.'Campaign=other';
  if ($id === $ids[0]) { $row['content_id'] = 999999; }
  else { $row['resource'] = strtoupper($resource).$separator.'campaign=other'; }
  if (false === $db->insert($table, $row)) throw new RuntimeException($db->last_error);
}
wp_slimstat::bump_data_version();
$data = new ReflectionProperty('wp_slimstat_admin', 'data_for_column'); $data->setAccessible(true);
$results = [];
foreach ([2,200] as $limit) foreach ([$ids,array_reverse($ids)] as $order) foreach (['on','no'] as $mode) {
  $_REQUEST['fs'] = ['user_agent'=>'equals ${marker}','limit_results'=>'equals '.$limit];
  $GLOBALS['wp_query']->posts = array_map('get_post', $order);
  $data->setValue(null, []);
  wp_slimstat::$settings['posts_column_pageviews'] = $mode;
  wp_slimstat_admin::init_data_for_column();
  $results[] = array_map(static function ($id) use ($data) { return (int) $data->getValue()['count'][$id]; }, $ids);
}
echo wp_json_encode($results);
`));
    expect(result).toEqual(Array.from({ length: 4 }, () => [[201, 201, 201], [2, 2, 2]]).flat());
    const params = new URLSearchParams({ post_type: 'page', 'fs[user_agent]': `equals ${marker}` });
    await page.goto('/wp-admin/edit.php?' + params);
    for (const id of ids) {
      const link = page.locator(`#post-${id} .column-wp-slimstat a`).first();
      await expect(link).toHaveText('201');
      const target = new URL((await link.getAttribute('href'))!);
      const filters = Buffer.from(JSON.stringify(Object.fromEntries([...target.searchParams].filter(([key]) => key.startsWith('fs[')).map(([key, value]) => [key.slice(3, -1), value])))).toString('base64');
      const count = runWordPressFixture(`<?php
require_once WP_PLUGIN_DIR.'/wp-slimstat/admin/view/wp-slimstat-db.php';
wp_set_current_user(get_user_by('login', '${ADMIN_USER}')->ID);
$_REQUEST['fs'] = wp_slash(json_decode(base64_decode('${filters}'), true));
wp_slimstat_db::init(); echo wp_slimstat_db::count_records();
`);
      expect(Number(count), `rendered link for page ${id} must retain the count's case-sensitive scope`).toBe(201);
    }
  });
}

test('@compat Top Bounce Pages links preserve stored resources and return their pageview (#458)', async ({ page }) => {
  const resources = [`/${marker}-bounce/`, `/${marker}-bounce`, '/%d8%aa%d8%b3%d8%aa-' + marker + '/', '/?bounce=' + marker, `/${marker}/?q=a+b/`, `/${marker}/?q=a%20b/`, `/${marker}/?q=a[.]b+$^/`];
  const encoded = Buffer.from(JSON.stringify(resources)).toString('base64');
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix.'slim_stats';
$db->delete($table, ['user_agent'=>'${marker}']);
foreach (json_decode(base64_decode('${encoded}'), true) as $i => $resource) {
  if (false === $db->insert($table, ['resource'=>$resource,'content_type'=>'page','dt'=>wp_slimstat::now()-60,'visit_id'=>800000+$i,'user_agent'=>'${marker}'])) throw new RuntimeException($db->last_error);
}
wp_slimstat::bump_data_version();
`);
  const params = new URLSearchParams({ page: 'slimview4', 'fs[user_agent]': `equals ${marker}` });
  await page.goto('/wp-admin/admin.php?' + params);
  const report = page.locator('#slim_p4_23');
  await report.scrollIntoViewIfNeeded();
  const links = report.locator('.inside p.slimstat-tooltip-trigger a.slimstat-filter-link');
  await expect(links).toHaveCount(resources.length);
  for (const resource of resources) {
    const hrefs = await links.evaluateAll(nodes => nodes.map(node => (node as HTMLAnchorElement).href));
    const href = hrefs.find(value => {
      const filter = new URL(value).searchParams.get('fs[resource]') || '';
      return filter.startsWith('matches ^') && filter.endsWith('$') && new RegExp(filter.slice(8)).test(resource);
    });
    expect(href, `missing filter for ${resource}`).toBeTruthy();
    await page.goto(href!);
    await expect(page.locator('#slim_p4_23')).not.toContainText('No pageviews match');
    await expect(links).toHaveCount(1);
    await page.goto('/wp-admin/admin.php?' + params);
    await report.scrollIntoViewIfNeeded();
  }
});
