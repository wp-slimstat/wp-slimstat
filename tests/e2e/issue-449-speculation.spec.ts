import { test, expect, chromium } from '@playwright/test';
import { snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, getPool, closeDb, installHeaderInjector, uninstallHeaderInjector, setHeaderOverrides } from './helpers/setup';
import { runWordPressFixture } from './helpers/chart';

test('stored speculative rows cannot displace verified checkout evidence @compat', async () => {
  const result = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
$marker = 'prefetch-checkout-' . uniqid();
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix.'slim_stats';
$visit = 1 + (int) $db->get_var("SELECT MAX(visit_id) FROM {$table}");
wp_slimstat::$is_programmatic_tracking = false;
wp_slimstat::$settings = array_merge(wp_slimstat::$settings, [
  'tracking'=>'on', 'set_tracker_cookie'=>'on', 'gdpr_enabled'=>'off', 'use_slimstat_banner'=>'off',
  'consent_integration'=>'', 'anonymous_tracking'=>'off', 'do_not_track'=>'off', 'ignore_wp_users'=>'off',
  'ignore_ip'=>'', 'ignore_users'=>'', 'ignore_resources'=>'', 'ignore_referers'=>'', 'ignore_content_types'=>'',
  'ignore_browsers'=>'', 'ignore_platforms'=>'', 'ignore_countries'=>'',
]);
foreach (['HTTP_SEC_PURPOSE','HTTP_PURPOSE','HTTP_X_MOZ','HTTP_X_PURPOSE'] as $header) unset($_SERVER[$header]);
$_SERVER = array_merge($_SERVER, ['HTTP_REFERER'=>home_url('/checkout/'), 'HTTP_USER_AGENT'=>'Mozilla/5.0', 'REMOTE_ADDR'=>'192.0.2.1', 'REQUEST_URI'=>'/checkout/']);
$_COOKIE = ['slimstat_tracking_code'=>\\SlimStat\\Tracker\\Utils::getValueWithChecksum($visit, \\SlimStat\\Tracker\\Utils::DOMAIN_VISIT)];
$method = new ReflectionMethod(\\SlimStat\\Ecommerce\\Integration::class, 'trackedPage'); $method->setAccessible(true);
$results = [];
try {
  foreach (['on','off'] as $ignore) foreach (['/other/','/checkout/'] as $prefetchPath) {
    $db->delete($table, ['user_agent'=>$marker]);
    wp_slimstat::$settings['ignore_prefetch'] = $ignore;
    $row = ['visit_id'=>$visit, 'dt'=>wp_slimstat::now()-10, 'resource'=>'/checkout/', 'browser_type'=>0, 'notes'=>'[ec:eligible][ec:checkout]', 'user_agent'=>$marker];
    if (false === $db->insert($table, $row)) throw new RuntimeException($db->last_error);
    $checkout = (int) $db->insert_id;
    // Older versions could mark the speculative row eligible before it was consumed.
    $row['dt']++; $row['resource']=$prefetchPath; $row['notes']='[pre:yes][ec:eligible]';
    if (false === $db->insert($table, $row)) throw new RuntimeException($db->last_error);
    $page = $method->invoke(null);
    $results[] = ['checkout'=>$page !== null && (int) $page['id'] === $checkout,
      'pageviews'=>(int) $db->get_var($db->prepare("SELECT COUNT(*) FROM {$table} WHERE user_agent=%s", $marker))];
    // A real newer page still owns the boundary; do not fall back past it to an older checkout.
    $row['dt']++; $row['resource']='/other/'; $row['notes']='[ec:eligible]';
    if (false === $db->insert($table, $row)) throw new RuntimeException($db->last_error);
    $results[] = ['newer_page_refused'=>$method->invoke(null) === null];
  }
} finally { $db->delete($table, ['user_agent'=>$marker]); }
echo wp_json_encode($results);
`));
  expect(result).toEqual(Array.from({ length: 4 }, () => [{ checkout: true, pageviews: 2 }, { newer_page_refused: true }]).flat());
});

test('ordinary commerce actions can activate only their verified speculative page @compat', async () => {
  const result = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
if (!function_exists('wc_get_page_id')) { function wc_get_page_id($page) { return 9; } }
$marker = 'prefetch-activation-' . uniqid();
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix.'slim_stats';
$visit = 1 + (int) $db->get_var("SELECT MAX(visit_id) FROM {$table}");
wp_slimstat::$is_programmatic_tracking = false;
$settings = array_merge(wp_slimstat::$settings, [
  'tracking'=>'on', 'javascript_mode'=>'off', 'set_tracker_cookie'=>'on', 'gdpr_enabled'=>'off',
  'use_slimstat_banner'=>'off', 'consent_integration'=>'', 'anonymous_tracking'=>'off', 'do_not_track'=>'off',
  'ignore_wp_users'=>'off', 'ignore_ip'=>'', 'ignore_users'=>'', 'ignore_resources'=>'', 'ignore_referers'=>'',
  'ignore_content_types'=>'', 'ignore_browsers'=>'', 'ignore_platforms'=>'', 'ignore_countries'=>'',
  'ignore_resource_parameters'=>'',
]);
$method = new ReflectionMethod(\\SlimStat\\Ecommerce\\Integration::class, 'trackedPage'); $method->setAccessible(true);
$cases = ['product','checkout','unused','other_resource','query_case','foreign_referrer','invalid_cookie','no_consent','excluded','newer_real_page','same_second_newer','expired','future','wrong_visit','malformed_header','bot','excluded_ip','no_pending_marker','read_failure','client_mode'];
$results = [];
try {
 foreach (['on','off'] as $ignore) foreach ($cases as $case) {
  $db->delete($table, ['user_agent'=>$marker]);
  wp_slimstat::$settings = array_merge($settings, ['ignore_prefetch'=>$ignore]);
  foreach (['HTTP_SEC_PURPOSE','HTTP_PURPOSE','HTTP_X_MOZ','HTTP_X_PURPOSE'] as $header) unset($_SERVER[$header]);
  $_SERVER = array_merge($_SERVER, ['HTTP_REFERER'=>home_url('/product/?edition=US'), 'HTTP_USER_AGENT'=>'Mozilla/5.0', 'REMOTE_ADDR'=>'192.0.2.1', 'REQUEST_METHOD'=>'POST']);
  $_COOKIE = ['slimstat_tracking_code'=>\\SlimStat\\Tracker\\Utils::getValueWithChecksum($visit, \\SlimStat\\Tracker\\Utils::DOMAIN_VISIT)];
  $row = ['visit_id'=>$visit,'dt'=>wp_slimstat::now()-10,'resource'=>'/product/?edition=US','browser_type'=>0,
    'content_type'=>'cpt:product','content_id'=>0,'notes'=>['pre:yes'],'user_agent'=>$marker];
  if ($case==='checkout') { $row['resource']='/checkout/'; $row['content_type']='page'; $row['content_id']=wc_get_page_id('checkout'); $_SERVER['HTTP_REFERER']=home_url('/checkout/'); }
  $row=\\SlimStat\\Ecommerce\\Integration::markPageview($row);
  $pending=in_array('ec:pending',$row['notes'],true) && !in_array('ec:eligible',$row['notes'],true) && !in_array('ec:product',$row['notes'],true) && !in_array('ec:checkout',$row['notes'],true);
  $row['notes']='['.implode('][',$row['notes']).']';
  if ($case==='expired') $row['dt']=wp_slimstat::now()-max(1,(int)(wp_slimstat::$settings['session_duration']??1800))-1;
  if ($case==='future') $row['dt']=wp_slimstat::now()+60;
  if ($case==='no_pending_marker') $row['notes']='[pre:yes]';
  if (false===$db->insert($table,$row)) throw new RuntimeException($db->last_error);
  $id=(int)$db->insert_id; $before=$row['notes'];
  if ($case==='unused') $_SERVER['HTTP_SEC_PURPOSE']='prefetch';
  if ($case==='other_resource') $_SERVER['HTTP_REFERER']=home_url('/other/');
  if ($case==='query_case') $_SERVER['HTTP_REFERER']=home_url('/product/?edition=us');
  if ($case==='foreign_referrer') $_SERVER['HTTP_REFERER']='https://outside.example/product/?edition=US';
  if ($case==='invalid_cookie') $_COOKIE['slimstat_tracking_code']='invalid';
  if ($case==='no_consent') { wp_slimstat::$settings['gdpr_enabled']='on'; wp_slimstat::$settings['use_slimstat_banner']='on'; }
  if ($case==='excluded') wp_slimstat::$settings['ignore_resources']='/product/*';
  if ($case==='wrong_visit') $_COOKIE['slimstat_tracking_code']=\\SlimStat\\Tracker\\Utils::getValueWithChecksum($visit+1, \\SlimStat\\Tracker\\Utils::DOMAIN_VISIT);
  if ($case==='malformed_header') $_SERVER['HTTP_X_MOZ']=['prefetch'];
  if ($case==='bot') $_SERVER['HTTP_USER_AGENT']='ClaudeBot';
  if ($case==='excluded_ip') wp_slimstat::$settings['ignore_ip']='192.0.2.1';
  if ($case==='client_mode') wp_slimstat::$settings['javascript_mode']='on';
  if (in_array($case,['newer_real_page','same_second_newer'],true)) {
    $other=$row; if ($case==='newer_real_page') $other['dt']++; $other['resource']='/other/'; $other['notes']='[ec:eligible]';
    if (false===$db->insert($table,$other)) throw new RuntimeException($db->last_error);
  }
  $failRead=static function ($sql) { return strpos($sql,'SELECT id, visit_id, dt, resource, notes, content_type, referer')===0 ? 'SELECT missing_activation_guard_column' : $sql; };
  $suppressed=$db->suppress_errors();
  if ($case==='read_failure') add_filter('query',$failRead);
  try { $page=$method->invoke(null); } finally { remove_filter('query',$failRead); $db->suppress_errors($suppressed); }
  $after=$db->get_var($db->prepare("SELECT notes FROM {$table} WHERE id=%d",$id));
  $accepted=in_array($case,['product','checkout'],true);
  $results[]=['case'=>$case,'pending'=>$pending,'accepted'=>$page!==null && (int)$page['id']===$id,'expected'=>$accepted,
    'notes_ok'=>$accepted ? strpos($after,'[ec:eligible]')!==false && strpos($after,'[ec:'.($case==='product'?'product':'checkout').']')!==false : $after===$before];
  if ($accepted) {
    $again=$method->invoke(null);
    $results[]=['replay'=>$again!==null && (int)$again['id']===$id && $after===$db->get_var($db->prepare("SELECT notes FROM {$table} WHERE id=%d",$id))];
  }
 }
} finally { $db->delete($table,['user_agent'=>$marker]); }
echo wp_json_encode($results);
`));
  for (const row of result) {
    if ('replay' in row) expect(row.replay).toBe(true);
    else {
      expect(row.accepted, row.case).toBe(row.expected);
      expect(row.pending, row.case).toBe(true);
      expect(row.notes_ok, row.case).toBe(true);
    }
  }
});

// A real navigation must consume the prefetch. Header-only HTTP tests cannot prove this.
for (const erasedMetadata of [false, true]) {
test(`Server mode retains A → B → C when Chromium consumes speculative documents (Fetch Metadata ${erasedMetadata ? 'erased' : 'intact'}) @compat`, async ({}, testInfo) => {
  const marker = `spec449-${Date.now()}`;
  const ids: number[] = [];
  let browser: Awaited<ReturnType<typeof chromium.launch>> | undefined;
  const events: unknown[] = [];
  await snapshotSlimstatOptions();
  try {
    installHeaderInjector();
    if (erasedMetadata) setHeaderOverrides({ 'Sec-Fetch-Mode': '', 'Sec-Fetch-Dest': '' });
    await setSlimstatOptions({ javascript_mode: 'off', anonymous_tracking: 'off', gdpr_enabled: 'off',
      set_tracker_cookie: 'on', enable_browscap: 'off', ignore_bots: 'on', ignore_prefetch: 'on',
      ignore_wp_users: 'off', is_tracking: 'on', do_not_track: 'off',
      ignore_ip: '', ignore_users: '', ignore_resources: '', ignore_content_types: '', ignore_browsers: '',
      ignore_languages: '', ignore_countries: '', ignore_referers: '' });
    const fixture = JSON.parse(runWordPressFixture(`<?php
      $result = [];
      foreach (['a','b','c'] as $name) {
        $id = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>'${marker}-'.$name,'post_title'=>'Speculation '.$name]);
        $result[$name] = ['id'=>$id, 'url'=>get_permalink($id)];
      }
      echo wp_json_encode($result);
    `));
    ids.push(...Object.values(fixture).map((p: any) => Number(p.id)));
    browser = await chromium.launch({ channel: 'chromium', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
    const context = await browser.newContext({ userAgent: `Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36 ${marker}` });
    const page = await context.newPage();
    const cdp = await context.newCDPSession(page);
    await cdp.send('Preload.enable');
    await cdp.send('Network.enable');
    await cdp.send('Network.setBlockedURLs', { urls: ['*wp-slimstat*.js*'] });
    cdp.on('Preload.prefetchStatusUpdated', e => events.push(e));
    cdp.on('Network.requestWillBeSent', e => events.push(e));
    await page.goto(fixture.a.url);
    for (const next of [fixture.b.url, fixture.c.url]) {
      await page.evaluate(url => {
        const link = document.createElement('a'); link.href = url; link.textContent = 'Next audited page';
        document.body.prepend(link);
        const rules = document.createElement('script'); rules.type = 'speculationrules';
        rules.textContent = JSON.stringify({ prefetch: [{ source: 'list', urls: [url] }] });
        document.head.append(rules);
      }, next);
      await expect.poll(() => events.some((e: any) => e.prefetchUrl === next && e.status === 'Ready')).toBe(true);
      await page.getByRole('link', { name: 'Next audited page', exact: true }).click();
      await expect(page).toHaveURL(next);
      await expect.poll(() => page.evaluate(() => (performance.getEntriesByType('navigation')[0] as any).deliveryType)).toBe('navigational-prefetch');
    }
    const [rows] = await getPool().query<any[]>('SELECT id, visit_id, browser_type, resource, notes FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id', [`%${marker}%`]);
    await testInfo.attach('database-and-preload-evidence', { body: JSON.stringify({ rows, events }, null, 2), contentType: 'application/json' });
    expect(rows).toHaveLength(3);
    expect(new Set(rows.map(r => Number(r.visit_id))).size).toBe(1);
    expect(rows.every(r => Number(r.visit_id) > 0 && Number(r.browser_type) !== 1)).toBe(true);
  } finally {
    if (browser) await browser.close();
    if (ids.length) runWordPressFixture(`<?php foreach (${JSON.stringify(ids)} as $id) { wp_delete_post($id, true); }`);
    await getPool().execute('DELETE FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]);
    uninstallHeaderInjector();
    await restoreSlimstatOptions();
    await closeDb();
  }
});
}
