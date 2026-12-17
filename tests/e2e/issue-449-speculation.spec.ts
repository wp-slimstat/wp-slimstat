import { test, expect, chromium } from '@playwright/test';
import { snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, getPool, closeDb, installHeaderInjector, uninstallHeaderInjector, setHeaderOverrides } from './helpers/setup';
import { runWordPressFixture } from './helpers/chart';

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
