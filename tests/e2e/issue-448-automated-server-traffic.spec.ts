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
      ignore_prefetch: 'on', ignore_wp_users: 'off', is_tracking: 'on', do_not_track: 'off',
      ignore_ip: '', ignore_users: '', ignore_resources: '', ignore_content_types: '',
      ignore_browsers: '', ignore_languages: '', ignore_countries: '', ignore_referers: '',
      automated_paths: '', automated_errors: 'off', automated_error_codes: '404',
      automated_error_count: '3', automated_error_window: '60',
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

  async function saveRules(request: any, options: Record<string, string>) {
    const url = `${BASE_URL}/wp-admin/admin.php?page=slimconfig&tab=4`;
    const html = await (await request.get(url)).text();
    const nonce = html.match(/name="slimstat_update_settings"[^>]*value="([^"]+)"/)?.[1];
    const saveNonce = html.match(/name="_wpnonce"[^>]*value="([^"]+)"/)?.[1];
    expect(nonce).toBeTruthy();
    expect(saveNonce).toBeTruthy();
    const form: Record<string, string> = { slimstat_update_settings: nonce!, _wpnonce: saveNonce!, Submit: 'Save Changes' };
    for (const [key, value] of Object.entries(options)) form[`options[${key}]`] = value;
    const response = await request.post(url, { form });
    expect(response.ok()).toBe(true);
    expect(await response.text()).toContain('Your new settings have been saved.');
  }

  for (const cookies of ['on', 'off', 'not returned']) {
    test(`path rule reclassifies the whole visit and later pages, cookies ${cookies}`, async ({ playwright, request }) => {
      await setSlimstatOptions({ set_tracker_cookie: cookies === 'off' ? 'off' : 'on' });
      await saveRules(request, { automated_paths: '/.env, /.env.local' });
      const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
      const other = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}-other` });
      try {
        const firstResponse = await client.get(`${BASE_URL}/?e2e=${marker}-first`);
        const signed = (await firstResponse.text()).match(/"id":"(\d+\.[a-f0-9]+)"/)?.[1];
        expect(signed).toBeTruthy();
        const options = cookies === 'not returned' ? { headers: { Cookie: '' } } : {};
        await client.get(`${BASE_URL}/?e2e=${marker}-second`, options);
        expect((await rows()).every(row => Number(row.browser_type) !== 1)).toBe(true);
        expect((await client.get(`${BASE_URL}/.env?e2e=${marker}-probe`, options)).status()).toBe(404);
        await client.get(`${BASE_URL}/?e2e=${marker}-later`, options);
        await expect.poll(async () => (await rows()).filter(row => Number(row.browser_type) === 1).length).toBe(4);
        expect(new Set((await rows()).map(row => Number(row.visit_id))).size).toBe(1);
        const update = await client.post(`${BASE_URL}/wp-admin/admin-ajax.php`, { form: { action: 'slimtrack', id: signed!, fv: 'beforeunload' } });
        expect((await update.text()).trim()).toBe(signed);
        expect((await rows()).every(row => Number(row.browser_type) === 1)).toBe(true);
        await other.get(`${BASE_URL}/?e2e=${marker}-other`);
        expect(Number((await rows()).at(-1).browser_type)).not.toBe(1);
      } finally { await client.dispose(); await other.dispose(); }
    });
  }

  test('concurrent 404 threshold reclassifies earlier and subsequent pages', async ({ playwright, request }) => {
    await saveRules(request, { automated_errors: 'on', automated_error_codes: '404', automated_error_count: '3', automated_error_window: '60' });
    const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
    try {
      await client.get(`${BASE_URL}/?e2e=${marker}-first`);
      const responses = await Promise.all([1, 2, 3].map(n => client.get(`${BASE_URL}/${marker}-missing-${n}`)));
      expect(responses.map(r => r.status())).toEqual([404, 404, 404]);
      await client.get(`${BASE_URL}/?e2e=${marker}-later`);
      await expect.poll(async () => (await rows()).filter(row => Number(row.browser_type) === 1).length).toBe(5);
    } finally { await client.dispose(); }
  });

  test('an isolated 404 and query text matching a path remain human', async ({ playwright, request }) => {
    await saveRules(request, { automated_paths: '/.env', automated_errors: 'on', automated_error_count: '3' });
    const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
    try {
      await client.get(`${BASE_URL}/?e2e=${marker}&path=/.env`);
      expect((await client.get(`${BASE_URL}/${marker}-broken-link`)).status()).toBe(404);
      await client.get(`${BASE_URL}/?e2e=${marker}-later`);
      expect(await rows()).toHaveLength(3);
      expect((await rows()).every(row => Number(row.browser_type) !== 1)).toBe(true);
    } finally { await client.dispose(); }
  });

  test('first-hit encoded suspicious path persists across subsequent navigation', async ({ playwright, request }) => {
    await saveRules(request, { automated_paths: '/.env*' });
    const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
    try {
      expect((await client.get(`${BASE_URL}/%2eenv.local?e2e=${marker}`)).status()).toBe(404);
      await client.get(`${BASE_URL}/?e2e=${marker}-later`);
      await expect.poll(async () => (await rows()).filter(row => Number(row.browser_type) === 1).length).toBe(2);
    } finally { await client.dispose(); }
  });

  test('HTTP path rules decode once and preserve literal plus signs', async ({ playwright, request }) => {
    await saveRules(request, { automated_paths: '/.env,/a+b' });
    const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
    try {
      expect((await client.get(`${BASE_URL}/%252eenv?e2e=${marker}-encoded`)).status()).toBe(404);
      expect(await rows()).toHaveLength(1);
      expect(Number((await rows())[0].browser_type)).not.toBe(1);
      expect((await client.get(`${BASE_URL}/a+b?e2e=${marker}-plus`)).status()).toBe(404);
      await expect.poll(async () => (await rows()).filter(row => Number(row.browser_type) === 1).length).toBe(2);
    } finally { await client.dispose(); }
  });

  test('rules respect consent and an expired cookieless visit gets a fresh classification', async ({ playwright, request }) => {
    await saveRules(request, { automated_paths: '/.env' });
    await setSlimstatOptions({ gdpr_enabled: 'on', anonymous_tracking: 'off', consent_integration: 'slimstat_banner', use_slimstat_banner: 'on' });
    const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
    try {
      await client.get(`${BASE_URL}/.env?e2e=${marker}-denied`);
      expect(await rows()).toHaveLength(0);
      await setSlimstatOptions({ gdpr_enabled: 'off' });
      await client.get(`${BASE_URL}/.env?e2e=${marker}-allowed`);
      await expect.poll(async () => Number((await rows())[0]?.browser_type)).toBe(1);
      const old = (await rows())[0];
      await getPool().execute('UPDATE wp_slim_stats SET dt = dt - 3601 WHERE id = ?', [old.id]);
      await client.get(`${BASE_URL}/?e2e=${marker}-new-session`);
      const fresh = (await rows()).at(-1);
      expect(Number(fresh.visit_id)).not.toBe(Number(old.visit_id));
      expect(Number(fresh.browser_type)).not.toBe(1);
    } finally { await client.dispose(); }
  });

  test('custom status rule uses the final response, including changes after tracking', async ({ playwright, request }) => {
    await saveRules(request, { automated_errors: 'on', automated_error_codes: '500', automated_error_count: '2', automated_error_window: '60' });
    const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
    try {
      for (let i = 0; i < 2; i++) {
        expect((await client.get(`${BASE_URL}/${marker}-missing-${i}`)).status()).toBe(404);
      }
      expect((await rows()).every(row => Number(row.browser_type) !== 1)).toBe(true);
      const responses = await Promise.all([1, 2].map(n => client.get(`${BASE_URL}/?e2e=${marker}-late-${n}`, { headers: { 'X-Slimstat-E2E-Status': '500' } })));
      expect(responses.map(r => r.status())).toEqual([500, 500]);
      await expect.poll(async () => (await rows()).filter(row => Number(row.browser_type) === 1).length).toBe(4);
    } finally { await client.dispose(); }
  });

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

  for (const [header, value] of [
    ['Sec-Purpose', 'prefetch'], ['Sec-Purpose', 'Prefetch; anonymous-client-ip'],
    ['Sec-Purpose', 'prefetch;prerender'], ['Purpose', 'prefetch'],
    ['X-Moz', 'prefetch'], ['X-Purpose', 'preview'],
  ]) {
    for (const exclude of ['on', 'off']) {
      test(`${header}: ${value}, Prefetch exclusion ${exclude}`, async ({ playwright }) => {
        await setSlimstatOptions({ ignore_prefetch: exclude });
        const client = await playwright.request.newContext({ storageState: { cookies: [], origins: [] }, userAgent: `${humanUA} ${marker}` });
        try {
          expect((await client.get(`${BASE_URL}/?e2e=${marker}`, { headers: { [header]: value } })).ok()).toBe(true);
          const found = await rows();
          expect(found).toHaveLength(exclude === 'on' ? 0 : 1);
          if (exclude === 'off') expect(found[0].notes).toContain('[pre:yes]');
        } finally { await client.dispose(); }
      });
    }
  }
});
