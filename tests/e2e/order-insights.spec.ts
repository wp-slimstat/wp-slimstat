import { test, expect, type Page } from '@playwright/test';
import { runWordPressFixture } from './helpers/chart';
import { closeDb, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, snapshotOption, restoreOption } from './helpers/setup';

let readinessKey: string;
const box = '#slimstat_order_insights';
let previousHpos: string;
function setStorageMode(enabled: boolean) {
  runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$sync = wc_get_container()->get(\\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\DataSynchronizer::class);
for ($batch = 0; $batch < 100 && $sync->get_total_pending_count(); $batch++) {
  $sync->process_batch($sync->get_next_batch_to_process(100));
}
if ($sync->get_total_pending_count()) throw new RuntimeException('Order fixture synchronization incomplete');
update_option('woocommerce_custom_orders_table_enabled', '${enabled ? 'yes' : 'no'}');
`);
}
test.beforeAll(async () => {
  await snapshotSlimstatOptions();
  await snapshotOption('slimstat_ecommerce_state');
  await snapshotOption('slimstat_e2e_license_state');
  await snapshotOption('slimstat_pro_license_verdict');
  readinessKey = runWordPressFixture('<?php echo SlimStat\\Tracker\\Acquisition::readinessKey();');
  await snapshotOption(readinessKey);
  await setSlimstatOptions({ is_tracking: 'on', order_insights: 'on', track_admin_pages: 'no' });
  previousHpos = runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
if (!SlimStat\\Ecommerce\\Integration::available()) throw new RuntimeException('WooCommerce is required for this scenario');
if (!SlimStat\\Ecommerce\\Integration::ready()) {
  add_filter('pre_as_enqueue_async_action', '__return_zero');
  add_filter('pre_schedule_event', '__return_false');
  SlimStat\\Ecommerce\\Integration::setup();
}
echo get_option('woocommerce_custom_orders_table_enabled', 'no');
`);
});
test.afterAll(async () => {
  const errors: unknown[] = [];
  try { if (previousHpos) setStorageMode(previousHpos === 'yes'); } catch (error) { errors.push(error); }
  for (const restore of [restoreSlimstatOptions, () => restoreOption('slimstat_e2e_license_state'),
    () => restoreOption('slimstat_pro_license_verdict'), () => restoreOption('slimstat_ecommerce_state'),
    async () => { if (readinessKey) await restoreOption(readinessKey); }, closeDb]) {
    try { await restore(); } catch (error) { errors.push(error); }
  }
  if (errors.length) throw new AggregateError(errors, 'Order fixture cleanup failed');
});

for (const scenario of ['case', 'clock', 'erasure', 'erasure-final', 'reassociation', 'dst', 'shared-browser', 'anonymous-prior-day', 'background-requests']) {
  test(`release review: ${scenario} @woocommerce`, () => {
    expect(runWordPressFixture(`<?php
$scenario = '${scenario}';
require WP_PLUGIN_DIR . '/wp-slimstat/tests/insight-release-review-fixture.php';
`)).toContain('PASS ' + scenario);
  });
}

for (const hpos of [false, true]) test.describe((hpos ? 'HPOS' : 'legacy orders') + ' @woocommerce', () => {
  let orderId: number, manualId: number, emptyId: number, anchor: number;
  let nonce: string;
  let fingerprint: string;
  async function open(page: Page, id = orderId) {
    await page.goto(hpos ? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}` : `/wp-admin/post.php?post=${id}&action=edit`);
    await page.locator(box).scrollIntoViewIfNeeded();
    nonce = (await page.locator(box + ' .slimstat-insight[data-action]').getAttribute('data-nonce'))!;
  }
  test.beforeAll(() => {
    setStorageMode(hpos);
    const data = runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix . 'slim_stats';
$order = wc_create_order(['created_via'=>'checkout', 'status'=>'completed']);
$empty = wc_create_order(['created_via'=>'checkout', 'status'=>'completed']);
$manual = wc_create_order(['created_via'=>'admin', 'status'=>'completed']);
foreach ([$order,$empty,$manual] as $o) { if (is_wp_error($o)) throw new RuntimeException('Order fixture failed'); SlimStat\\Ecommerce\\Integration::sync($o->get_id()); }
$fp = 'placement-order-' . $order->get_id(); $ids=[]; $now = wp_slimstat::now();
for ($v=1; $v<=4; $v++) for ($p=1; $p<=2; $p++) {
  if (false === $db->insert($table, ['dt'=>$now-(5-$v)*DAY_IN_SECONDS+$p, 'visit_id'=>$order->get_id()*10+$v, 'fingerprint'=>$fp, 'resource'=>'/journey-visit-'.$v.'/page-'.$p, 'browser_type'=>0, 'traffic_source'=>$v===1?'Google':($v===4?'Newsletter':'Referral'), 'traffic_channel'=>'referral'])) throw new RuntimeException($db->last_error);
  $ids[]=$db->insert_id;
}
if (false === $db->update(SlimStat\\Ecommerce\\Integration::table(), ['stat_id'=>$ids[6]], ['order_id'=>$order->get_id(), 'item_id'=>0])) throw new RuntimeException('Association fixture failed');
update_option(SlimStat\\Tracker\\Acquisition::readinessKey(), '1', false);
echo wp_json_encode([$order->get_id(),$manual->get_id(),$empty->get_id(),$ids[6],$fp]);
`);
    [orderId, manualId, emptyId, anchor, fingerprint] = JSON.parse(data);
  });
  test.afterAll(() => {
    runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
foreach ([${orderId || 0},${manualId || 0},${emptyId || 0}] as $id) { if ($id && ($o=wc_get_order($id))) $o->delete(true); }
$db=wp_slimstat::$wpdb;
if (${orderId || 0}) $db->delete(SlimStat\\Ecommerce\\Integration::table(), ['order_id'=>${orderId || 0}]);
if ('' !== '${fingerprint || ''}') $db->delete($GLOBALS['wpdb']->prefix . 'slim_stats', ['fingerprint'=>'${fingerprint || ''}']);
`);
  });

  test('FREE limits totals, sources and pages to the verified checkout visit', async ({ page }) => {
    const state = (await (await page.request.post('/wp-admin/admin-ajax.php', { form: { action:'e2e_license', state:'invalid' } })).json()).data.state;
    await open(page);
    await expect(page.locator(box)).toContainText('1 recorded visit. Across 1 calendar day.');
    await expect(page.locator(box)).toContainText('First recorded source: Newsletter. Last recorded source: Newsletter.');
    await expect(page.locator(box)).toContainText('/journey-visit-4/page-1');
    await expect(page.locator(box)).toContainText('/journey-visit-4/page-2');
    for (const visit of [1, 2, 3]) await expect(page.locator(box)).not.toContainText('/journey-visit-' + visit + '/');
    await expect(page.locator(box).locator('.slimstat-insight__pro')).toHaveCount(state === 'no-pro' ? 1 : 0);
  });

  test('licensed history shows the checkout visit without an upsell; Free-only retains its preview', async ({ page }) => {
    const state = (await (await page.request.post('/wp-admin/admin-ajax.php', { form: { action:'e2e_license', state:'valid' } })).json()).data.state;
    await open(page);
    await expect(page.locator(box)).toContainText('1 recorded visit. Across 1 calendar day.');
    await expect(page.locator(box)).toContainText('First recorded source: Newsletter. Last recorded source: Newsletter.');
    for (const visit of [1, 2, 3]) await expect(page.locator(box)).not.toContainText('/journey-visit-' + visit + '/');
    if (state === 'no-pro') {
      await expect(page.getByRole('link', { name: 'Explore Pro order insights', exact: true })).toHaveAttribute('href', /page=slimpro.*utm_content=order-journey#ss-pro-order-journey$/);
      await expect(page.locator(box)).toContainText('Pro feature preview, not your data');
      await page.getByRole('link', { name: 'Explore Pro order insights', exact: true }).click();
      const section = page.locator('#ss-pro-order-journey');
      await expect(section.getByRole('heading', { name: 'Insights beside each WooCommerce order' })).toBeVisible();
      await expect(section.getByRole('link', { name: /Get Pro for these insights/ })).toHaveAttribute('href', /utm_campaign=admin-insights&utm_content=order-journey$/);
      return;
    }
    expect(state).toBe('valid');
    await expect(page.locator(box)).toContainText('/journey-visit-4/page-2');
    await expect(page.locator(box)).toContainText('Recorded time to order:');
    await expect(page.locator(box).locator('.slimstat-insight__pro')).toHaveCount(0);
  });

  test('missing history explains gaps, and manual orders have no placement', async ({ page }) => {
    await open(page, emptyId);
    await expect(page.locator(box)).toContainText('No visit history for this order');
    await expect(page.locator(box)).toContainText('No history is inferred from an email address or IP');
    await expect(page.locator(box).locator('.slimstat-insight__pro')).toHaveCount(0);
    await page.goto(hpos ? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${manualId}` : `/wp-admin/post.php?post=${manualId}&action=edit`);
    await expect(page.locator(box)).toHaveCount(0);
    expect((await page.request.post('/wp-admin/admin-ajax.php',{form:{action:'slimstat_order_insights',security:nonce,id:String(manualId)}})).status()).toBe(403);
  });

  test('large licensed journeys paginate without losing or duplicating pageviews', async ({ page }) => {
    const state = (await (await page.request.post('/wp-admin/admin-ajax.php', { form: { action:'e2e_license', state:'valid' } })).json()).data.state;
    runWordPressFixture(`<?php
$db=wp_slimstat::$wpdb; $table=$GLOBALS['wpdb']->prefix.'slim_stats'; $now=(int)$db->get_var($db->prepare('SELECT dt FROM '.SlimStat\\Ecommerce\\Integration::table().' WHERE order_id=%d AND item_id=0', ${orderId}));
if (!$now) throw new RuntimeException('Missing order timestamp');
for ($n=1;$n<=205;$n++) if (false === $db->insert($table, ['dt'=>$now-400+$n, 'visit_id'=>${orderId}*10+4, 'fingerprint'=>'${fingerprint}', 'resource'=>'/pagination-'.$n, 'browser_type'=>0])) throw new RuntimeException($db->last_error);
`);
    try {
      await open(page);
      if (state === 'no-pro') {
        await expect(page.locator(box + ' .slimstat-insight__journey ul li')).toHaveCount(200);
        await expect(page.locator(box).getByRole('button', { name:'Earlier activity', exact:true })).toHaveCount(0);
        return;
      }
      expect(state).toBe('valid');
      const entries = page.locator(box + ' .slimstat-insight__journey ul li');
      await expect(entries).toHaveCount(200);
      const recent = await entries.allTextContents();
      await page.locator(box).getByRole('button', { name:'Earlier activity', exact:true }).click();
      await expect(entries).toHaveCount(7);
      const earlier = await entries.allTextContents();
      expect(new Set([...recent,...earlier]).size).toBe(207);
      await expect(page.locator(box + ' .slimstat-insight__content')).toBeFocused();
      await page.locator(box).getByRole('button', { name:'Most recent activity', exact:true }).click();
      await expect(entries).toHaveCount(200);
      expect(await entries.allTextContents()).toEqual(recent);
      const empty = await page.request.post('/wp-admin/admin-ajax.php', { form:{action:'slimstat_order_insights',security:nonce,id:String(orderId),cursor:'1:1'} });
      expect(empty.status()).toBe(200);
      const html = (await empty.json()).data.html;
      expect(html).toContain('No earlier recorded activity is available');
      expect(html).toContain('Most recent activity');
    } finally {
      runWordPressFixture(`<?php $db=wp_slimstat::$wpdb; $db->query($db->prepare("DELETE FROM {$GLOBALS['wpdb']->prefix}slim_stats WHERE fingerprint=%s AND resource LIKE %s", '${fingerprint}', '/pagination-%'));`);
    }
  });

  test('missing browser fingerprint uses only the verified checkout visit', async ({ page }) => {
    runWordPressFixture(`<?php wp_slimstat::$wpdb->update($GLOBALS['wpdb']->prefix.'slim_stats', ['fingerprint'=>''], ['id'=>${anchor}]);`);
    try {
      await open(page);
      await expect(page.locator(box)).toContainText('1 recorded visit');
      await expect(page.locator(box)).toContainText('Only the verified checkout visit is shown');
      await expect(page.locator(box)).not.toContainText('/journey-visit-1/');
    } finally {
      runWordPressFixture(`<?php wp_slimstat::$wpdb->update($GLOBALS['wpdb']->prefix.'slim_stats', ['fingerprint'=>'${fingerprint}'], ['id'=>${anchor}]);`);
    }
  });

  test('authors cannot retrieve order history with their own valid nonce', async ({ browser }) => {
    const context = await browser.newContext({ storageState:'tests/e2e/.auth/author.json' });
    try {
      const cookie = (await context.cookies()).find(value => value.name.startsWith('wordpress_logged_in_'))!;
      const encoded = Buffer.from(decodeURIComponent(cookie.value)).toString('base64');
      const authorNonce = runWordPressFixture(`<?php $cookie=base64_decode('${encoded}'); $_COOKIE[LOGGED_IN_COOKIE]=$cookie; $id=wp_validate_auth_cookie($cookie,'logged_in'); if (!$id) throw new RuntimeException('Invalid test session'); wp_set_current_user($id); echo wp_create_nonce('slimstat_order_insights');`);
      const response = await context.request.post('/wp-admin/admin-ajax.php', { form:{action:'slimstat_order_insights',security:authorNonce,id:String(orderId)} });
      expect(response.status()).toBe(403);
      expect(await response.text()).not.toContain('/journey-visit-');
    } finally { await context.close(); }
  });

  test('erasure removes previously viewed history immediately', async ({ page }) => {
    await open(page);
    await expect(page.locator(box)).toContainText('1 recorded visit');
    runWordPressFixture(`<?php SlimStat\\Ecommerce\\Integration::db()->update(SlimStat\\Ecommerce\\Integration::table(), ['erased'=>1,'stat_id'=>null], ['order_id'=>${orderId}]);`);
    try {
      await open(page);
      await expect(page.locator(box)).toContainText('No visit history for this order');
      await expect(page.locator(box)).not.toContainText('/journey-visit-');
    } finally {
      runWordPressFixture(`<?php SlimStat\\Ecommerce\\Integration::db()->update(SlimStat\\Ecommerce\\Integration::table(), ['erased'=>0,'stat_id'=>${anchor}], ['order_id'=>${orderId},'item_id'=>0]);`);
    }
  });

  for (const query of ['SELECT traffic_source AS source', 'SELECT id, visit_id, dt, resource, traffic_source AS source']) test('successful empty lookup stays safe: '+query, async ({ page }) => {
    await page.request.post('/wp-admin/admin-ajax.php', { form:{action:'e2e_license',state:'invalid'} });
    await open(page);
    const encoded = Buffer.from(query).toString('base64');
    runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable database required');
$code = <<<'PHP'
<?php
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING || DB_NAME !== 'tests-wordpress') return;
add_filter('query', static function ($sql) {
 if (($_POST['action'] ?? '')==='slimstat_order_insights' && strpos($sql,base64_decode('${encoded}'))!==false) return 'SELECT * FROM ('.$sql.') AS disappearing_history WHERE 1=0';
 return $sql;
});
PHP;
file_put_contents(WPMU_PLUGIN_DIR.'/placements-replay.php',$code);
`);
    try {
      const response = await page.request.post('/wp-admin/admin-ajax.php', { form:{action:'slimstat_order_insights',security:nonce,id:String(orderId)} });
      expect(response.status()).toBe(200);
      const html = (await response.json()).data.html;
      expect(html).toContain('No retained pageviews');
      expect(html).not.toContain('/journey-visit-');
      expect(html).not.toContain('1 recorded visit');
    } finally {
      runWordPressFixture(`<?php @unlink(WPMU_PLUGIN_DIR.'/placements-replay.php');`);
    }
  });

  test('invalid nonce, malformed cursor and disabled placement fail closed', async ({ page }) => {
    await open(page);
    const form = {action:'slimstat_order_insights',security:nonce,id:String(orderId)};
    expect((await page.request.post('/wp-admin/admin-ajax.php',{form:{...form,security:'invalid'}})).status()).toBe(403);
    expect((await page.request.post('/wp-admin/admin-ajax.php',{form:{...form,cursor:'1:2 OR 1=1'}})).status()).toBe(400);
    await setSlimstatOptions({order_insights:'no'});
    expect((await page.request.post('/wp-admin/admin-ajax.php',{form})).status()).toBe(403);
    await setSlimstatOptions({order_insights:'on'});
  });
});
