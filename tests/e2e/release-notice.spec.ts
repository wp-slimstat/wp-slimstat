/** Post-update announcement: site window, per-user/version dismissal, honest Pro discovery. */
import { test, expect, Page, Request } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { runWordPressFixture } from './helpers/chart';
import { ADMIN_USER, AUTHOR_USER } from './helpers/env';
import { closeDb, getPool, restoreOption, snapshotOption, setOptionValue, restoreSlimstatOptions, snapshotSlimstatOptions, setSlimstatOption } from './helpers/setup';
import { getProState, requireProBooted, setProLicense } from './helpers/pro-state';

const here = path.dirname(fileURLToPath(import.meta.url));
const ANCHOR = 'slimstat_release_notice_since';
const DISMISS = 'slimstat_notice_dismissals_1_release-6-1-5';
const PROBE = '_transient_slimstat_migration_probe';
const OPTIONS = [ANCHOR, PROBE, '_transient_timeout_slimstat_migration_probe', 'slimstat_migration_dismissed'];
const PAGES = ['/wp-admin/index.php', '/wp-admin/plugins.php'];
const DAY = 86400;
const notice = (page: Page) => page.locator('#slimstat-notice-latest-news');
let admin: number, author: number;
let saved: any[] = [];
async function meta(user: number, key: string, value?: string | null): Promise<string | null> {
  const db = getPool();
  if (value !== undefined) {
    await db.execute('DELETE FROM wp_usermeta WHERE user_id=? AND meta_key=?', [user, key]);
    if (value !== null) await db.execute('INSERT INTO wp_usermeta (user_id,meta_key,meta_value) VALUES (?,?,?)', [user,key,value]);
  }
  const [rows] = await db.execute('SELECT meta_value FROM wp_usermeta WHERE user_id=? AND meta_key=?', [user,key]) as any;
  return rows[0]?.meta_value ?? null;
}
async function simulateUpdate(page: Page, days = 0, migrationOwed = false) {
  await setSlimstatOption(page, 'notice_latest_news', 'on');
  await setSlimstatOption(page, 'display_notifications', 'on');
  for (const user of [admin, author]) await meta(user, DISMISS, null);
  runWordPressFixture(`<?php update_option('${ANCHOR}', ['version'=>SLIMSTAT_ANALYTICS_VERSION,'since'=>time()-${days}*DAY_IN_SECONDS],false);`);
  await setOptionValue(PROBE, migrationOwed ? 'dirty' : 'clean');
  await setOptionValue(OPTIONS[2], String(Math.floor(Date.now()/1000) + DAY));
  if (migrationOwed) await setOptionValue(OPTIONS[3], null);
}
const isDismissal = (r: Request) => r.url().includes('admin-ajax.php') && (r.postData() ?? '').includes('action=slimstat_dismiss_notice');

test.describe('release announcement', () => {
  test.describe.configure({ mode: 'serial' });
  test.beforeAll(async () => {
    await snapshotSlimstatOptions();
    for (const option of OPTIONS) await snapshotOption(option);
    const [users] = await getPool().execute('SELECT ID,user_login FROM wp_users WHERE user_login IN (?,?)', [ADMIN_USER, AUTHOR_USER]) as any;
    admin = users.find((u: any) => u.user_login === ADMIN_USER).ID;
    author = users.find((u: any) => u.user_login === AUTHOR_USER).ID;
    [saved] = await getPool().execute('SELECT user_id,meta_key,meta_value FROM wp_usermeta WHERE user_id IN (?,?) AND meta_key=?', [admin, author, DISMISS]) as any;
  });
  test.afterAll(async () => {
    try {
      for (const user of [admin, author]) await meta(user, DISMISS, null);
      for (const row of saved) await getPool().execute('INSERT INTO wp_usermeta (user_id,meta_key,meta_value) VALUES (?,?,?)', [row.user_id,row.meta_key,row.meta_value]);
    } finally {
      try { await restoreSlimstatOptions(); }
      finally { try { for (const option of OPTIONS) await restoreOption(option); } finally { await closeDb(); } }
    }
  });

  test('a successful version upgrade anchors one window before either placement renders', async ({ page }) => {
    await simulateUpdate(page);
    runWordPressFixture(`<?php delete_option('${ANCHOR}'); wp_slimstat::$settings['version']='6.1.4'; wp_slimstat::update_option('slimstat_options',wp_slimstat::$settings); `);
    await page.goto('/wp-admin/edit.php');
    const original = runWordPressFixture(`<?php echo json_encode(get_option('${ANCHOR}'));`).trim();
    const state = JSON.parse(original);
    const pro = await getProState(page);
    const licensed = pro.pro_booted && pro.pro_license === 'valid';
    expect(state.version).toBe('6.1.5');
    expect(Math.abs(state.since - Math.floor(Date.now()/1000))).toBeLessThan(30);
    for (const url of PAGES) {
      await page.goto(url);
      await expect(notice(page)).toHaveCount(1);
      await expect(notice(page)).toContainText(licensed ? 'Deeper insights, right where you work.' : 'Your stats, right where you work.');
      await expect(notice(page).locator('.slimstat-release-features li')).toHaveCount(3);
      await expect(notice(page).locator('.slimstat-release-feature')).toHaveCount(0);
      await expect(notice(page).locator('.slimstat-release-badge')).toHaveCount(licensed ? 3 : 0);
      await expect(notice(page).locator('.slimstat-release-features')).toContainText(licensed ? '28 days of traffic' : 'Today’s traffic');
      await expect(notice(page).locator('.slimstat-release-features')).toContainText(licensed ? 'Last 30 minutes' : 'Post editor');
      await expect(notice(page).locator('.slimstat-release-features')).toContainText(licensed ? 'Time to order' : 'Order insights');
      await expect(notice(page)).toContainText('WooCommerce');
      expect(runWordPressFixture(`<?php echo json_encode(get_option('${ANCHOR}'));`).trim()).toBe(original);
    }
    for (const url of ['/wp-admin/edit.php','/wp-admin/admin.php?page=slimview2']) {
      await page.goto(url); await expect(notice(page)).toHaveCount(0);
    }
  });
  for (const at of PAGES) {
    test(`keyboard dismissal at ${at} persists across both placements`, async ({ page }) => {
      await simulateUpdate(page); await page.goto(at);
      let posts = 0; page.on('request', r => { if (isDismissal(r)) posts++; });
      const response = page.waitForResponse(r => isDismissal(r.request()));
      await notice(page).getByRole('button', { name: 'Dismiss this SlimStat release announcement' }).focus();
      await page.keyboard.press('Enter');
      expect((await response).ok()).toBe(true);
      await expect(notice(page)).toHaveCount(0);
      await expect(page.locator('.wrap h1').first()).toBeFocused();
      expect(await meta(admin, DISMISS)).toContain('stamp');
      expect(await meta(author, DISMISS)).toBeNull();
      for (const url of PAGES) { await page.goto(url); await expect(notice(page)).toHaveCount(0); }
      expect(posts).toBe(1);
    });
  }
  test('day 13 shows and day 14 expires, even without any first exposure', async ({ page }) => {
    await simulateUpdate(page,13); await page.goto(PAGES[0]); await expect(notice(page)).toBeVisible();
    await simulateUpdate(page,14);
    for (const url of PAGES) { await page.goto(url); await expect(notice(page)).toHaveCount(0); }
  });
  test('an older release cannot dismiss this release and missing or stale windows stay hidden', async ({ page }) => {
    await simulateUpdate(page);
    await meta(admin,DISMISS,'a:2:{s:5:"stamp";s:64:"'+ '0'.repeat(64) +'";s:5:"until";i:0;}');
    await page.goto(PAGES[0]); await expect(notice(page)).toBeVisible();
    runWordPressFixture(`<?php update_option('${ANCHOR}',['version'=>'6.1.4','since'=>time()],false);`);
    await page.reload(); await expect(notice(page)).toHaveCount(0);
    await setOptionValue(ANCHOR,null); await page.reload(); await expect(notice(page)).toHaveCount(0);
  });
  test('migration and notification preferences suppress the banner without extending expiry', async ({ page }) => {
    await simulateUpdate(page,0,true); await page.goto(PAGES[0]); await expect(notice(page)).toHaveCount(0);
    await simulateUpdate(page); await setSlimstatOption(page,'display_notifications','no');
    await page.reload(); await expect(notice(page)).toHaveCount(0);
  });
  test('dismissal requires both a valid nonce and administrator permission', async ({ page, browser }) => {
    await simulateUpdate(page); await page.goto(PAGES[0]);
    const form = await notice(page).evaluate(el => ({action:'slimstat_dismiss_notice',key:(el as HTMLElement).dataset.noticeKey!,stamp:(el as HTMLElement).dataset.noticeStamp!,snooze:'0',nonce:(el as HTMLElement).dataset.noticeNonce!}));
    const invalid = await page.request.post('/wp-admin/admin-ajax.php',{form:{...form,nonce:'invalid'}});
    expect(invalid.status()).toBe(403); expect(await meta(admin,DISMISS)).toBeNull();
    const context = await browser.newContext({storageState:path.join(here,'.auth/author.json')});
    try {
      const p = await context.newPage();
      await p.goto(PAGES[0]); await expect(notice(p)).toHaveCount(0);
      const denied = await p.request.post('/wp-admin/admin-ajax.php',{form});
      expect(denied.status()).toBe(403); expect(await meta(author,DISMISS)).toBeNull();
    } finally { await context.close(); }
  });
  test('feature highlights open the usable workflow and record their placement', async ({ page }) => {
    await simulateUpdate(page);
    for (const setting of ['add_dashboard_widgets', 'dashboard_summary', 'editor_insights', 'order_insights']) await setSlimstatOption(page, setting, 'on');
    const hidden = await meta(admin, 'metaboxhidden_dashboard');
    try {
      await meta(admin, 'metaboxhidden_dashboard', null);
      await page.goto(PAGES[0]);
      const links = notice(page).locator('.slimstat-release-feature-link');
      await expect(links).toHaveCount(3);
      const expectedOrder = runWordPressFixture(`<?php
        wp_set_current_user(${admin});
        echo \\SlimStat\\Ecommerce\\Integration::available()
          ? (\\Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled() ? 'wc-orders' : 'shop_order') : 'guide';
      `).trim();
      const destinations = await links.evaluateAll(items => items.map(el => ({ href: (el as HTMLAnchorElement).href, feature: (el as HTMLElement).dataset.promotionContent })));
      expect(destinations.find(x=>x.feature==='dashboard-home')!.href).toMatch(/index\.php#slimstat_dashboard_insights$/);
      expect(destinations.find(x=>x.feature==='post-editor')!.href).toMatch(/\/edit\.php$/);
      expect(destinations.find(x=>x.feature==='order-journey')!.href).toContain(expectedOrder === 'guide' ? '#ss-pro-order-journey' : expectedOrder);
      if (expectedOrder !== 'guide') {
        const original = runWordPressFixture(`<?php echo get_option('woocommerce_custom_orders_table_enabled', 'no');`).trim();
        try {
          for (const [mode, path] of [['yes', 'admin.php?page=wc-orders'], ['no', 'edit.php?post_type=shop_order']]) {
            runWordPressFixture(`<?php update_option('woocommerce_custom_orders_table_enabled', '${mode}');`);
            await page.goto(PAGES[0]);
            await expect(notice(page).locator('a[data-promotion-content="order-journey"]')).toHaveAttribute('href', new RegExp(path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$'));
          }
        } finally { runWordPressFixture(`<?php update_option('woocommerce_custom_orders_table_enabled', '${original}');`); }
      }
      for (const { href, feature } of destinations) {
        await page.goto(PAGES[0]);
        await page.evaluate(() => { (window as any).featureClicks=[]; document.addEventListener('slimstat:promotion', (event:any) => (window as any).featureClicks.push(event.detail)); document.querySelectorAll('.slimstat-release-feature-link').forEach(el=>el.addEventListener('click',event=>event.preventDefault())); });
        await notice(page).locator(`a[data-promotion-content="${feature}"]`).click();
        expect(await page.evaluate(feature => (window as any).featureClicks.some((event:any)=>event.event==='click' && event.content===feature && event.campaign==='release-6-1-5'), feature)).toBe(true);
        await page.goto('about:blank');
        const response = await page.goto(href);
        expect(response?.status()).toBe(200);
        if (feature === 'dashboard-home') await expect(page.locator('#slimstat_dashboard_insights')).toBeVisible();
        if (feature === 'post-editor') await expect(page.locator('#posts-filter')).toBeVisible();
        if (feature === 'order-journey' && expectedOrder === 'guide') await expect(page.locator('#ss-pro-order-journey')).toBeVisible();
      }
    } finally { await meta(admin, 'metaboxhidden_dashboard', hidden); }
  });
  test('editor discovery respects tracked content types', async ({ page }) => {
    await simulateUpdate(page);
    await setSlimstatOption(page, 'editor_insights', 'on');
    const original = JSON.parse(runWordPressFixture(`<?php echo json_encode(wp_slimstat::$settings['ignore_content_types'] ?? '');`).trim());
    try {
      for (const [excluded, destination] of [['post', /edit\.php\?post_type=page$/], ['page', /\/edit\.php$/], ['post, page', /#ss-pro-post-editor$/], ['p*', /#ss-pro-post-editor$/], ['', /\/edit\.php$/]] as const) {
        await setSlimstatOption(page, 'ignore_content_types', excluded);
        for (const at of PAGES) {
          await page.goto(at);
          await expect(notice(page).locator('a[data-promotion-content="post-editor"]')).toHaveAttribute('href', destination);
        }
      }
    } finally { await setSlimstatOption(page, 'ignore_content_types', original); }
  });
  test('purchase or customer actions match entitlement and use release attribution', async ({ page }) => {
    await simulateUpdate(page); const pro = await getProState(page); await page.goto(PAGES[0]);
    const primary = notice(page).locator('.slimstat-release-primary');
    await expect(primary).toHaveText(pro.pro_booted && pro.pro_license === 'valid' ? /Explore your Pro features/ : /Explore what's new/);
    await expect(primary).toHaveAttribute('href',/page=slimpro.*utm_campaign=release-6-1-5.*#ss-pro-new-insights/);
    const secondary = notice(page).locator('.slimstat-release-secondary');
    if (pro.pro_booted && pro.pro_license === 'valid') {
      await expect(secondary).toHaveText('Manage your Pro account');
      await expect(secondary).toHaveAttribute('href',/^https:\/\/my.wp-slimstat.com\/account\/.*utm_campaign=release-6-1-5/);
    } else {
      await expect(secondary).toHaveText('Discover Pro');
      const link = new URL((await secondary.getAttribute('href'))!);
      expect(link.origin+link.pathname).toBe('https://wp-slimstat.com/pricing/');
      expect(link.searchParams.get('utm_campaign')).toBe('release-6-1-5');
      expect(link.searchParams.get('utm_source')).toBe('wp-slimstat');
    }
    await primary.click();
    await expect(page.locator('#ss-pro-new-insights')).toBeVisible();
    await expect(page.locator('#ss-pro-new-insights')).toContainText('Start with useful stats in Free.');
  });
  test('locked Pro recovers its license without a second purchase prompt', async ({ page }) => {
    await requireProBooted(page); await simulateUpdate(page);
    try {
      await setProLicense(page,'invalid'); await page.goto(PAGES[0]);
      await expect(notice(page).locator('.slimstat-release-secondary')).toHaveText(/Open License settings/);
      await expect(notice(page).locator('.slimstat-release-features')).toContainText('Today’s traffic');
      await expect(notice(page).locator('.slimstat-release-badge')).toHaveCount(0);
      await expect(notice(page).locator('.slimstat-release-primary')).toHaveText(/Explore what's new/);
      await expect(notice(page).getByRole('link',{name:'Discover Pro'})).toHaveCount(0);
    } finally { await setProLicense(page,'valid'); }
  });
  test('local measurements record banner impressions, clicks and successful dismissals', async ({ page }) => {
    await simulateUpdate(page);
    await page.addInitScript(() => { sessionStorage.clear(); (window as any).releaseEvents=[]; document.addEventListener('slimstat:promotion',e => (window as any).releaseEvents.push((e as CustomEvent).detail)); });
    await page.goto(PAGES[1]);
    await notice(page).scrollIntoViewIfNeeded();
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect.poll(() => page.evaluate(() => (window as any).releaseEvents.some((e: any) => e.event==='impression' && e.content==='release-banner'))).toBe(true);
    for (const link of await notice(page).locator('.slimstat-release-actions a').all()) {
      await link.evaluate(el => { el.addEventListener('click',e=>e.preventDefault(),{once:true}); (el as HTMLElement).click(); });
    }
    await notice(page).getByRole('button').click(); await expect(notice(page)).toHaveCount(0);
    const events = await page.evaluate(() => (window as any).releaseEvents);
    expect(events.filter((e: any)=>e.event==='click')).toHaveLength(2);
    expect(events.some((e: any)=>e.event==='dismiss' && e.content==='release-banner' && e.release==='6.1.5')).toBe(true);
  });
  test('discovery feedback follows user interaction and respects reduced motion', async ({ page }) => {
    await simulateUpdate(page);
    await page.setViewportSize({ width: 1440, height: 1000 });
    for (const rtl of [false, true]) for (const reducedMotion of ['reduce', 'no-preference'] as const) {
      await page.emulateMedia({ reducedMotion });
      await page.mouse.move(0, 0);
      await page.goto(PAGES[0]);
      if (rtl) await page.evaluate(() => { document.documentElement.dir = 'rtl'; document.body.classList.add('rtl'); });
      const primary = notice(page).locator('.slimstat-release-primary');
      const arrow = primary.locator('span');
      const resting = await arrow.evaluate(el => getComputedStyle(el).transform);
      const before = await notice(page).boundingBox();
      await primary.hover();
      await primary.focus();
      if (reducedMotion === 'reduce') {
        expect(await arrow.evaluate(el => getComputedStyle(el).transform)).toBe(resting);
        expect(await arrow.evaluate(el => getComputedStyle(el).transitionDuration)).toBe('0s');
      } else {
        await expect.poll(() => arrow.evaluate(el => new DOMMatrixReadOnly(getComputedStyle(el).transform).m41)).toBe(rtl ? -3 : 3);
      }
      expect(await notice(page).boundingBox()).toEqual(before);
    }
  });
  test('release text and discovery links retain readable contrast', async ({ page }) => {
    await simulateUpdate(page); await page.goto(PAGES[0]);
    for (const link of await notice(page).getByRole('link').all()) for (const state of ['rest', 'hover', 'focus']) {
      await page.mouse.move(0, 0);
      await link.evaluate(el => (el as HTMLElement).blur());
      if (state === 'hover') await link.hover();
      if (state === 'focus') await link.focus();
      const ratios = await notice(page).evaluate(root => {
        const canvas = document.createElement('canvas'); canvas.width = canvas.height = 1;
        const context = canvas.getContext('2d', { willReadFrequently: true })!;
        const rgba = (color: string) => {
          context.clearRect(0, 0, 1, 1); context.fillStyle = color; context.fillRect(0, 0, 1, 1);
          return Array.from(context.getImageData(0, 0, 1, 1).data);
        };
        const luminance = (rgb: number[]) => rgb.slice(0, 3).map(n => {
          const c = n / 255; return c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4;
        }).reduce((sum, c, i) => sum + c * [.2126, .7152, .0722][i], 0);
        return Array.from(root.querySelectorAll('h2, .slimstat-release-kicker, .slimstat-release-feature-title, .slimstat-release-badge, .slimstat-release-note, a, button')).filter(el => (el as HTMLElement).offsetHeight > 0).map(el => {
          let surface: Element | null = el;
          while (surface && rgba(getComputedStyle(surface).backgroundColor)[3] === 0) surface = surface.parentElement;
          const foreground = luminance(rgba(getComputedStyle(el).color));
          const background = luminance(rgba(getComputedStyle(surface!).backgroundColor));
          return { text: el.textContent, ratio: (Math.max(foreground, background) + .05) / (Math.min(foreground, background) + .05) };
        });
      });
      for (const { text, ratio } of ratios) expect(ratio, `${state}: ${text}`).toBeGreaterThanOrEqual(4.5);
    }
  });
  test('responsive, RTL and reduced-motion layouts retain all content and accessible controls', async ({ page }, info) => {
    await simulateUpdate(page);
    for (const at of PAGES) for (const width of [1920,1600,1440,1280,1024,820,728,640,390,320]) for (const rtl of [false,true]) {
      await page.setViewportSize({width,height:1000}); await page.emulateMedia({reducedMotion:'reduce'});
      await page.goto(at);
      if (rtl) await page.evaluate(()=>{ document.documentElement.dir='rtl'; document.body.classList.add('rtl'); });
      const box = (await notice(page).boundingBox())!;
      await info.attach(`release-size-${at.includes('plugins') ? 'plugins' : 'dashboard'}-${width}-${rtl ? 'rtl' : 'ltr'}`, { body: JSON.stringify(box), contentType: 'application/json' });
      await notice(page).screenshot({path:info.outputPath(`release-${at.includes('plugins') ? 'plugins' : 'dashboard'}-${width}-${rtl?'rtl':'ltr'}.png`)});
      if (width === 1440 && !rtl) await page.screenshot({path:info.outputPath(`release-${at.includes('plugins') ? 'plugins' : 'dashboard'}-full.png`), fullPage:true});
      if (width >= 1024) expect(box.height).toBeLessThanOrEqual(150);
      expect(box.width).toBeLessThanOrEqual(width);
      const wrapper = (await page.locator('#wpbody-content > .wrap').boundingBox())!;
      expect(Math.abs(box.x - wrapper.x), 'banner aligns with wrapper start').toBeLessThanOrEqual(1);
      expect(Math.abs(box.x + box.width - wrapper.x - wrapper.width), 'banner aligns with wrapper end').toBeLessThanOrEqual(1);
      expect(await notice(page).evaluate(el=>el.scrollWidth<=el.clientWidth)).toBe(true);
      const title = (await page.locator('.wrap h1').first().boundingBox())!;
      expect(box.y).toBeGreaterThanOrEqual(title.y+title.height);
      await expect(notice(page).getByText('WooCommerce', { exact: true })).toBeVisible();
      for (const badge of await notice(page).locator('.slimstat-release-badge').all()) await expect(badge).toBeVisible();
      const button = notice(page).getByRole('button'); const bounds = (await button.boundingBox())!;
      expect(bounds.width).toBeGreaterThanOrEqual(44); expect(bounds.height).toBeGreaterThanOrEqual(44);
      for (const control of [button, ...await notice(page).getByRole('link').all()]) {
        const target = (await control.boundingBox())!;
        expect(target.height).toBeGreaterThanOrEqual(44);
        await control.focus(); await expect(control).toBeFocused();
        expect(await control.evaluate(el=>getComputedStyle(el).outlineStyle)).not.toBe('none');
      }
      if (at === PAGES[0] && width === 1440 && !rtl) await info.attach('release-banner-markup', {body:await notice(page).evaluate(el => {
        const copy = el.cloneNode(true) as HTMLElement;
        for (const attr of Array.from(copy.attributes)) if (attr.name.startsWith('data-')) copy.removeAttribute(attr.name);
        return copy.outerHTML;
      }), contentType:'text/html'});
    }
  });
});
