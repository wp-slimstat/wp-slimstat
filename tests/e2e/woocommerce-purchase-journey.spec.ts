/**
 * The only automated proof that checkout PII -- buyer name and billing email --
 * never reaches wp_slim_stats, alongside session continuity and the cart ->
 * checkout -> order-received referer chain.
 *
 * Tagged @woocommerce because it needs a prerequisite most lanes cannot have:
 * WooCommerce 10.6.2 declares `Requires at least: 6.8`, and the lane that runs
 * the FULL suite is the committed baseline, WordPress 6.4. So the tag routes it,
 * in .github/workflows/ci.yml: the 6.4 lane runs the suite with
 * --grep-invert @woocommerce, and the lane named by WOO_E2E_LANE (7.1 / PHP 8.3,
 * blocking) installs a pinned WooCommerce and greps it back in. The isolated
 * census driver carves it out for the same reason -- it too boots 6.4.
 *
 * The alternative was to let it self-skip on a missing prerequisite. That would
 * have removed the PII proof on every lane while the suite stayed green, which is
 * why helpers/woocommerce-store.php raises instead of skipping. Do not soften that
 * into a skip; move the lane instead.
 */
import { test, expect } from '@playwright/test';
import { readFileSync } from 'fs';
import { runWordPressFixture } from './helpers/chart';
import { getCorrelatedRows, shopperJourney } from './helpers/journeys';
import { clearStatsTable, closeDb, installMuPluginByName, uninstallMuPluginByName, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions } from './helpers/setup';

test.use({ channel: 'chromium' });

const fixtureSource = readFileSync(new URL('./helpers/woocommerce-store.php', import.meta.url), 'utf8').replace(/^<\?php\s*/, '');
function fixture(mode: 'seed' | 'cleanup', runId: string, blocks = false): any {
  return JSON.parse(runWordPressFixture(`<?php\n$fixture_mode = '${mode}'; $fixture_run = '${runId}'; $fixture_blocks = ${blocks ? 'true' : 'false'};\n${fixtureSource}`));
}

for (const server of [false, true]) for (const prefetch of [false, true]) for (const blocks of [false, true]) test(`WooCommerce ${server ? 'Server' : 'Client'} ${blocks ? 'Blocks' : 'classic'} ${prefetch ? 'prefetched' : 'direct'} purchase preserves session, attribution and excludes checkout PII from analytics @woocommerce`, async ({ page, browser }, testInfo) => {
  const runId = `woo-journey-${Date.now()}`;
  await snapshotSlimstatOptions();
  installMuPluginByName('mail-sink-mu-plugin.php');
  const context = await browser.newContext({ storageState: { cookies: [], origins: [] },
    userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36' });
  try {
    // Missing WooCommerce is an explicit prerequisite failure, never excluded shipping coverage.
    const store = fixture('seed', runId, blocks);
    runWordPressFixture('<?php SlimStat\\Ecommerce\\Integration::setup(); SlimStat\\Ecommerce\\Integration::import();');
    await testInfo.attach('woocommerce-version', { body: store.version, contentType: 'text/plain' });
    await clearStatsTable();
    await setSlimstatOptions({ gdpr_enabled: 'off', ignore_resource_parameters: 'e2e_run', javascript_mode: server ? 'off' : 'on', set_tracker_cookie: 'on', tracking_request_method: 'ajax', track_same_domain_referers: 'on', ignore_wp_users: 'no', ignore_bots: 'off' });
    const shopper = await context.newPage();
    if (server) {
      const cdp = await context.newCDPSession(shopper);
      await cdp.send('Network.enable');
      await cdp.send('Network.setBlockedURLs', { urls: ['*wp-slimstat*.js*'] });
    }
    const result = await shopperJourney(shopper, runId, store, blocks, !server, prefetch ? async url => {
      const cdp = await context.newCDPSession(shopper);
      const events: any[] = [];
      await cdp.send('Preload.enable');
      cdp.on('Preload.prefetchStatusUpdated', event => events.push(event));
      await shopper.goto(new URL('/', url).href);
      await shopper.evaluate(next => {
        const link = document.createElement('a'); link.href = next; link.textContent = 'Audited product';
        document.body.prepend(link);
        const rules = document.createElement('script'); rules.type = 'speculationrules';
        rules.textContent = JSON.stringify({ prefetch: [{ source: 'list', urls: [next] }] });
        document.head.append(rules);
      }, url);
      await expect.poll(() => events.some(e => e.prefetchUrl === url && e.status === 'Ready')).toBe(true);
      await shopper.getByRole('link', { name: 'Audited product', exact: true }).click();
      await expect.poll(() => shopper.evaluate(() => (performance.getEntriesByType('navigation')[0] as any).deliveryType)).toBe('navigational-prefetch');
      await testInfo.attach('successful-product-prefetch', { body: JSON.stringify(events), contentType: 'application/json' });
    } : undefined);
    const rows = await getCorrelatedRows(runId);
    await testInfo.attach('purchase-evidence', { body: JSON.stringify({ result, rows }, null, 2), contentType: 'application/json' });
    expect(rows.length).toBeGreaterThanOrEqual(4);
    const visits = new Set(rows.map(row => Number(row.visit_id)));
    expect(visits.size).toBe(1);
    expect([...visits][0]).toBeGreaterThan(0);
    const cart = rows.find(row => row.resource.includes(`${runId}-cart`));
    const checkouts = rows.filter(row => row.resource.includes(`${runId}-checkout`) && !row.resource.includes('order-received'));
    const checkout = checkouts[0];
    const order = rows.find(row => row.resource.includes('order-received'));
    expect(cart?.referer).toContain(new URL(store.product).pathname);
    expect(checkout?.referer).toContain(`${runId}-cart`);
    expect(order?.referer).toContain(`${runId}-checkout`);
    expect(JSON.stringify(rows)).not.toContain('E2EPurchaseBuyer');
    expect(JSON.stringify(rows)).not.toContain(store.email);
    const savedOrder = JSON.parse(runWordPressFixture(`<?php $orders = wc_get_orders(['billing_email' => '${runId}@example.test', 'limit' => -1]); echo wp_json_encode(array_map(static function ($order) { return ['status' => $order->get_status(), 'total' => $order->get_total()]; }, $orders));`));
    // The control assertion: the journey really transacted, and it is unpaid (BACS
    // leaves the order on-hold), so the analytics rows above describe a real purchase.
    // Compared NUMERICALLY. WC_Abstract_Order::get_total() returns the stored prop
    // through wc_format_decimal(), which trims trailing zeros -- a store that saved
    // "1" and one that saved "1.00" are the same order, and this test is not about
    // WooCommerce's decimal formatting. A string compare here failed on WooCommerce
    // 10.6.2 with `Received "1"`, which reads as a broken purchase and is not one.
    expect(savedOrder).toHaveLength(1);
    expect(savedOrder[0].status).toBe('on-hold');
    expect(Number(savedOrder[0].total)).toBe(1);
    const commerce = JSON.parse(runWordPressFixture(`<?php
      add_filter('pre_wp_mail', '__return_true');
      $order = wc_get_orders(['billing_email' => '${runId}@example.test', 'limit' => 1])[0];
      SlimStat\\Ecommerce\\Integration::sync($order->get_id());
      $db = SlimStat\\Ecommerce\\Integration::db();
      $table = SlimStat\\Ecommerce\\Integration::table();
      $before = $db->get_row($db->prepare("SELECT stat_id, status FROM {$table} WHERE order_id = %d AND item_id = 0", $order->get_id()), ARRAY_A);
      $order->update_status('completed');
      SlimStat\\Ecommerce\\Integration::sync($order->get_id());
      $after = $db->get_row($db->prepare("SELECT stat_id, status, net FROM {$table} WHERE order_id = %d AND item_id = 0", $order->get_id()), ARRAY_A);
      $events = $db->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}slim_events WHERE notes = '[ec:cart]'");
      echo wp_json_encode(compact('before', 'after', 'events'));
    `));
    await testInfo.attach('commerce-order-association', { body: JSON.stringify(commerce), contentType: 'application/json' });
    expect(Number(commerce.before.stat_id)).toBeGreaterThan(0);
    expect(commerce.before.status).toBe('on-hold');
    expect(commerce.after.stat_id).toBe(commerce.before.stat_id);
    expect(commerce.after.status).toBe('completed');
    expect(Number(commerce.after.net)).toBe(1);
    expect(Number(commerce.events)).toBeGreaterThan(0);
    expect(rows.some(row => row.notes.includes('[ec:product]'))).toBe(true);
    // Server mode may also retain an unused duplicate prefetch; only the consumed row gains a stage.
    expect(checkouts.some(row => row.notes.includes('[ec:checkout]'))).toBe(true);
    expect(order?.notes).not.toContain('[ec:checkout]');
  } finally {
    // Cleanup first, browser teardown last. Once a test has timed out, every Playwright
    // call rejects immediately with "Test ended" -- so a context.close() standing in front
    // of the fixture cleanup skips it, and the NEXT attempt dies at "Unclean Woo fixture
    // found" instead of at whatever actually broke. That is how run 34522086225 hid its own
    // cause behind its retry. Nothing below is a Playwright call except the close itself.
    // The fixture saves cleanup state before its first write, including partial failures.
    try {
      fixture('cleanup', runId);
    } finally {
      await restoreSlimstatOptions();
      uninstallMuPluginByName('mail-sink-mu-plugin.php');
      await closeDb();
      await context.close().catch(() => {});
    }
  }
});
