import { test, expect } from '@playwright/test';
import { snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions, getPool, closeDb } from './helpers/setup';
import { BASE_URL } from './helpers/env';

const humanUA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

test.describe('Automated server traffic — #448 @compat', () => {
  let marker: string;
  test.beforeEach(async () => {
    marker = `issue448-${Date.now()}`;
    await snapshotSlimstatOptions();
    await setSlimstatOptions({
      javascript_mode: 'off', anonymous_tracking: 'off', gdpr_enabled: 'off',
      set_tracker_cookie: 'off', enable_browscap: 'off', ignore_bots: 'on',
      ignore_prefetch: 'on', ignore_wp_users: 'off', tracking: 'on', do_not_track: 'off',
      ignore_ip: '', ignore_users: '', ignore_resources: '', ignore_content_types: '',
      ignore_browsers: '', ignore_languages: '', ignore_countries: '', ignore_referers: '',
    });
  });
  test.afterEach(async () => {
    try { await getPool().execute('DELETE FROM wp_slim_stats WHERE resource LIKE ?', [`%${marker}%`]); }
    finally { await restoreSlimstatOptions(); }
  });
  test.afterAll(async () => { await closeDb(); });

  async function rows() {
    const [found] = await getPool().query<any[]>(
      'SELECT id, visit_id, browser_type, notes FROM wp_slim_stats WHERE resource LIKE ? ORDER BY id', [`%${marker}%`],
    );
    return found;
  }

  for (const [method, resource] of [['HEAD', '/'], ['GET', '/robots.txt'], ['GET', '/favicon.ico']]) {
    test(`${method} ${resource} creates no pageview or visit`, async ({ playwright }) => {
      const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
      try {
        const response = await client.fetch(`${BASE_URL}${resource}?e2e=${marker}-excluded`, { method });
        expect(response.status()).toBeLessThan(400);
        expect(await rows()).toHaveLength(0);
        // Prove tracking is live with the same visitor and settings.
        expect((await client.get(`${BASE_URL}/?e2e=${marker}-human`)).ok()).toBe(true);
        const humans = await rows();
        expect(humans).toHaveLength(1);
        expect(Number(humans[0].visit_id)).toBeGreaterThan(0);
        expect(Number(humans[0].browser_type)).not.toBe(1);
      } finally { await client.dispose(); }
    });
  }

  for (const agent of ['Chrome Privacy Preserving Prefetch Proxy', 'Mozilla/5.0 (Gort)', 'Mozilla/5.0 (compatible; Gort/1.0)']) {
    for (const exclude of ['on', 'off']) {
      test(`${agent}: Bots exclusion ${exclude}`, async ({ playwright }) => {
        await setSlimstatOptions({ ignore_bots: exclude });
        const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: agent });
        try {
          const resource = agent.startsWith('Chrome') ? '/.well-known/traffic-advice' : '/';
          const response = await client.get(`${BASE_URL}${resource}?e2e=${marker}`);
          expect(response.status()).toBe(resource === '/' ? 200 : 404);
          const found = await rows();
          expect(found).toHaveLength(exclude === 'on' ? 0 : 1);
          if (exclude === 'off') expect(Number(found[0].browser_type)).toBe(1);
        } finally { await client.dispose(); }
      });
    }
  }

  for (const [resource, destination] of [
    ['/wp-content/uploads/woocommerce-placeholder-300x300.png', 'image'],
    ['/wp-content/uploads/missing-theme-ogimage.JPG', ''],
    ['/checkout/order-received/123/undefinedwc/store/v1/cart/', ''],
    ['/', 'empty'],
    ['/wp-json/wc/store/v1/cart', 'empty'],
  ]) {
    test(`background request ${resource} ${destination} is not a pageview #469 #470`, async ({ playwright }) => {
      const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: humanUA });
      try {
        const headers = destination ? { 'Sec-Fetch-Dest': destination } : {};
        expect((await client.get(`${BASE_URL}${resource}?e2e=${marker}-noise`, { headers })).status()).toBeLessThan(500);
        expect(await rows()).toHaveLength(0);
        expect((await client.get(`${BASE_URL}/?e2e=${marker}-document`, { headers: { 'Sec-Fetch-Dest': 'document' } })).ok()).toBe(true);
        expect(await rows()).toHaveLength(1);
      } finally { await client.dispose(); }
    });
  }

  // Modern Server prefetch may be the only document request for a real navigation.
  for (const [header, value, retainInServerMode] of [
    ['Sec-Purpose', 'prefetch', true], ['Sec-Purpose', 'Prefetch; anonymous-client-ip', true],
    ['Sec-Purpose', 'prefetch;prerender', true], ['Purpose', 'prefetch', true],
    ['X-Moz', 'prefetch', false], ['X-Purpose', 'preview', false],
  ] as const) {
    for (const exclude of ['on', 'off']) {
      test(`${header}: ${value}, Prefetch exclusion ${exclude}`, async ({ playwright }) => {
        await setSlimstatOptions({ ignore_prefetch: exclude });
        const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
        try {
          expect((await client.get(`${BASE_URL}/?e2e=${marker}`, { headers: { [header]: value } })).ok()).toBe(true);
          const found = await rows();
          const expectedRows = exclude === 'on' && !retainInServerMode ? 0 : 1;
          expect(found).toHaveLength(expectedRows);
          if (expectedRows) {
            expect(found[0].notes).toContain('[pre:yes]');
            expect(Number(found[0].visit_id)).toBeGreaterThan(0);
            expect(Number(found[0].browser_type)).not.toBe(1);
          }
        } finally { await client.dispose(); }
      });
    }
  }
});
