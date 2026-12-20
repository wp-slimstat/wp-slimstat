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

test('commerce attribution preserves document identity, upgrade rows and concurrent callbacks @compat', async () => {
  const [savedState] = await getPool().execute(
    "SELECT option_value, autoload FROM wp_options WHERE option_name = 'slimstat_ecommerce_state'"
  ) as any;
  try {
    const result = JSON.parse(runWordPressFixture(`<?php
if (DB_NAME !== 'tests-wordpress') throw new RuntimeException('Disposable tests-wordpress required');
if (!function_exists('wc_get_page_id')) { function wc_get_page_id($page) { return 9; } }
$marker = 'prefetch-identity-' . uniqid();
$db = wp_slimstat::$wpdb; $table = $GLOBALS['wpdb']->prefix.'slim_stats'; $events = $GLOBALS['wpdb']->prefix.'slim_events';
$visit = 1 + (int) $db->get_var("SELECT MAX(visit_id) FROM {$table}");
wp_slimstat::$is_programmatic_tracking = false;
$settings = array_merge(wp_slimstat::$settings, [
  'tracking'=>'on', 'javascript_mode'=>'off', 'set_tracker_cookie'=>'on', 'gdpr_enabled'=>'off',
  'use_slimstat_banner'=>'off', 'consent_integration'=>'', 'anonymous_tracking'=>'off', 'do_not_track'=>'off',
  'ignore_wp_users'=>'off', 'ignore_ip'=>'', 'ignore_users'=>'', 'ignore_resources'=>'', 'ignore_referers'=>'',
  'ignore_content_types'=>'', 'ignore_browsers'=>'', 'ignore_platforms'=>'', 'ignore_countries'=>'',
  'ignore_resource_parameters'=>'e2e_run',
]);
$cases = ['plain_product','plain_checkout','plain_wrong_document','same_document','localized_pending','localized_eligible',
  'legacy_product','legacy_checkout','legacy_unused','legacy_invalid_cookie','legacy_excluded','legacy_expired','legacy_wrong_query',
  'race_activated','race_newer_same_document','race_write_failure','race_deleted','race_resource_changed','race_unmarked','race_newer_page','race_still_pending','race_consent_withdrawn'];
$results = []; $ids = [];
try {
 foreach (['on','off'] as $ignore) foreach ($cases as $case) {
  $db->delete($table, ['user_agent'=>$marker]);
  $caseStart=count($ids);
  wp_slimstat::$settings = array_merge($settings, ['ignore_prefetch'=>$ignore]);
  foreach (['HTTP_SEC_PURPOSE','HTTP_PURPOSE','HTTP_X_MOZ','HTTP_X_PURPOSE'] as $header) unset($_SERVER[$header]);
  $_SERVER = array_merge($_SERVER, ['HTTP_USER_AGENT'=>'Mozilla/5.0', 'REMOTE_ADDR'=>'192.0.2.1', 'REQUEST_METHOD'=>'POST']);
  $_COOKIE = ['slimstat_tracking_code'=>\\SlimStat\\Tracker\\Utils::getValueWithChecksum($visit, \\SlimStat\\Tracker\\Utils::DOMAIN_VISIT)];
  $checkout = in_array($case,['plain_checkout','legacy_checkout'],true);
  $resource = $checkout ? '/?page_id='.wc_get_page_id('checkout') : '/?post_type=product&p=42';
  if (strpos($case,'localized_')===0) $resource='/caf%c3%a9/';
  $_SERVER['HTTP_REFERER']=home_url(str_replace('%c3%a9','%C3%A9',$resource));
  if ($case==='plain_product') $_SERVER['HTTP_REFERER'].='&e2e_run=ignored';
  if ($case==='legacy_wrong_query') $_SERVER['HTTP_REFERER']=home_url('/?post_type=product&p=43');
  $row=['visit_id'=>$visit,'dt'=>wp_slimstat::now()-10,'resource'=>$resource,'browser_type'=>0,
    'content_type'=>$checkout?'page':'cpt:product','content_id'=>$checkout?wc_get_page_id('checkout'):42,
    'notes'=>'[pre:yes][ec:pending]','user_agent'=>$marker];
  $ordinary=0;
  if (in_array($case,['plain_product','plain_checkout','plain_wrong_document','same_document'],true)) {
    $earlier=$row; $earlier['dt']--; $earlier['resource']=$case==='same_document'?$resource:'/'; $earlier['notes']='[ec:eligible][ec:product]';
    if (false===$db->insert($table,$earlier)) throw new RuntimeException($db->last_error);
    $ordinary=(int)$db->insert_id; $ids[]=$ordinary;
  }
  if ($case==='plain_wrong_document') $row['resource']='/?post_type=product&p=43';
  if (strpos($case,'legacy_')===0) $row['notes']='[pre:yes][ec:eligible]';
  if ($case==='legacy_expired') $row['dt']=wp_slimstat::now()-max(1,(int)(wp_slimstat::$settings['session_duration']??1800))-1;
  if ($case==='localized_eligible') $row['notes']='[ec:eligible][ec:product]';
  if (false===$db->insert($table,$row)) throw new RuntimeException($db->last_error);
  $id=(int)$db->insert_id; $ids[]=$id; $before=$row['notes'];
  if ($case==='legacy_unused') $_SERVER['HTTP_SEC_PURPOSE']='prefetch';
  if ($case==='legacy_invalid_cookie') $_COOKIE['slimstat_tracking_code']='invalid';
  if ($case==='legacy_excluded') wp_slimstat::$settings['ignore_resources']='/*';
  $updates=0;
  $race=null;
  $race=static function ($sql) use (&$race,&$updates,&$ids,$case,$db,$table,$id,$row,$resource) {
    if (strpos($sql,"UPDATE {$table} SET notes = CONCAT(notes,")!==0) return $sql;
    $updates++; remove_filter('query',$race);
    if ($case==='race_write_failure') return "UPDATE {$table} SET missing_activation_marker=1 WHERE id={$id}";
    if ($case==='race_still_pending') return "UPDATE {$table} SET notes=notes WHERE id={$id}";
    if ($case==='race_deleted') $db->delete($table,['id'=>$id]);
    elseif ($case==='race_unmarked') $db->update($table,['notes'=>'[pre:yes]'],['id'=>$id]);
    else {
      $values=['notes'=>'[pre:yes][ec:pending][ec:activated][ec:eligible][ec:product]'];
      if ($case==='race_resource_changed') $values['resource']='/other/';
      if (false===$db->update($table,$values,['id'=>$id])) throw new RuntimeException($db->last_error);
      if ($case==='race_consent_withdrawn') { wp_slimstat::$settings['gdpr_enabled']='on'; wp_slimstat::$settings['use_slimstat_banner']='on'; }
      if (in_array($case,['race_newer_page','race_newer_same_document'],true)) {
        $other=$row; $other['dt']++; $other['resource']=$case==='race_newer_page'?'/other/':$resource; $other['notes']='[ec:eligible]';
        if (false===$db->insert($table,$other)) throw new RuntimeException($db->last_error);
        $ids[]=(int)$db->insert_id;
      }
    }
    return $sql;
  };
  if (strpos($case,'race_')===0) add_filter('query',$race);
  if ($case==='race_write_failure') {
    $state=get_option(\\SlimStat\\Ecommerce\\Integration::STATE,[]); unset($state['error']);
    update_option(\\SlimStat\\Ecommerce\\Integration::STATE,$state,false);
  }
  $suppressed=$db->suppress_errors();
  try { \\SlimStat\\Ecommerce\\Integration::cart('fixture',42); }
  finally { remove_filter('query',$race); $db->suppress_errors($suppressed); }
  $accepted=in_array($case,['plain_product','plain_checkout','same_document','localized_pending','localized_eligible','legacy_product','legacy_checkout','race_activated','race_newer_same_document'],true);
  $expected=$accepted?($case==='same_document'?$ordinary:$id):0;
  if ($case==='race_newer_same_document') $expected=(int)end($ids);
  // Include every row created by this case, even a concurrent or subsequently deleted row.
  $caseIds=implode(',',array_map('intval',array_slice($ids,$caseStart)));
  $eventIds=array_map('intval',$db->get_col("SELECT id FROM {$events} WHERE id IN ({$caseIds}) AND event_description='ecommerce_add_to_cart' ORDER BY id"));
  $notes=$db->get_var($db->prepare("SELECT notes FROM {$table} WHERE id=%d",$id));
  $results[]=['case'=>$case,'ignore'=>$ignore,'events'=>$eventIds,'expected'=>$expected?[$expected]:[],
    'stage'=>$accepted && $case!=='same_document' ? strpos((string)$notes,'[ec:'.($checkout?'checkout':'product').']')!==false : true,
    'failure_reported'=>$case!=='race_write_failure'||!empty(get_option(\\SlimStat\\Ecommerce\\Integration::STATE)['error']),
    'preference'=>!in_array($case,['same_document','race_write_failure'],true)||$notes===$before,'race_once'=>strpos($case,'race_')!==0||$updates===1];
 }
} finally {
 if ($ids) $db->query("DELETE FROM {$events} WHERE id IN (".implode(',',array_map('intval',$ids)).")");
 $db->delete($table,['user_agent'=>$marker]);
}
echo wp_json_encode($results);
`));
    expect(result).toHaveLength(44);
    for (const row of result) {
      const label = `${row.case} ignore_prefetch=${row.ignore}`;
      expect.soft(row.events, label).toEqual(row.expected);
      expect.soft(row.failure_reported, label).toBe(true);
      expect.soft(row.stage, label).toBe(true);
      expect.soft(row.preference, label).toBe(true);
      expect.soft(row.race_once, label).toBe(true);
    }
  } finally {
    if (savedState.length) {
      await getPool().execute(
        "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('slimstat_ecommerce_state', ?, ?) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
        [savedState[0].option_value, savedState[0].autoload]
      );
    } else {
      await getPool().execute("DELETE FROM wp_options WHERE option_name = 'slimstat_ecommerce_state'");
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
