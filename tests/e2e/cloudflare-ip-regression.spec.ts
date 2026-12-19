/**
 * E2E regression tests for issue #150:
 * Cloudflare IP geolocation uses proxy IP instead of visitor's real IP.
 *
 * Proves that when CF-Ray is present, getCfClientIp() returns the
 * CF-Connecting-IP for geolocation — and that without CF-Ray the
 * header is ignored (anti-spoofing).
 *
 * Uses DB-IP provider (IP-based lookup) to isolate the IP selection logic.
 * On local dev, REMOTE_ADDR is 127.0.0.1 (private) → no country.
 * With the fix, CF-Connecting-IP (public IP) is used → resolves country.
 */
import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { syncBuiltinESMExports } from 'node:module';
import { WP_ROOT } from './helpers/env';
import {
  installOptionMutator,
  installHeaderInjector, uninstallHeaderInjector, setHeaderOverrides, clearHeaderOverrides,
  uninstallOptionMutator,
  setSlimstatOption,
  snapshotSlimstatOptions,
  restoreSlimstatOptions,
  clearStatsTable,
  getLatestStat,
  closeDb,
} from './helpers/setup';

/** Poll getLatestStat until a row appears or timeout (avoids fixed waitForTimeout). */
async function waitForStat(marker: string, timeoutMs = 10_000, intervalMs = 250) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const stat = await getLatestStat(marker);
    if (stat) return stat;
    await new Promise((r) => setTimeout(r, intervalMs));
  }
  return null;
}

test.describe('Issue #150: Cloudflare IP geolocation regression', () => {
  test.setTimeout(60_000);

  test.beforeAll(async () => {
    installOptionMutator();
    installHeaderInjector();
  });

  test.beforeEach(async ({ page }) => {
    await snapshotSlimstatOptions();
    await clearStatsTable();
    // All tests use DB-IP (IP-based lookup) with GDPR off to isolate getCfClientIp()
    await setSlimstatOption(page, 'geolocation_provider', 'dbip');
    await setSlimstatOption(page, 'geolocation_country', 'no');
    await setSlimstatOption(page, 'gdpr_enabled', 'off');
  });

  test.afterEach(async () => {
    clearHeaderOverrides();
    await restoreSlimstatOptions();
  });

  test.afterAll(async () => {
    uninstallHeaderInjector();
    uninstallOptionMutator();
    await closeDb();
  });

  test('header fixtures remain complete while their replacement is written', () => {
    const file = path.join(WP_ROOT, 'wp-content', 'e2e-header-overrides.json');
    const previous = { 'REMOTE_ADDR': '173.245.48.1', 'CF-Ray': 'previous-fixture' };
    const next = { ...previous, 'CF-Ray': 'replacement-fixture', 'CF-Connecting-IP': '8.8.8.8' };
    setHeaderOverrides(previous);
    const write = fs.writeFileSync;
    let duringWrite: unknown;
    try {
      // Observe a reader between two writes, as a mounted filesystem can expose them.
      fs.writeFileSync = ((target: fs.PathOrFileDescriptor, data: string, options: any) => {
        write(target, data.slice(0, Math.floor(data.length / 2)), options);
        try { duringWrite = JSON.parse(fs.readFileSync(file, 'utf8')); }
        catch { duringWrite = 'incomplete JSON'; }
        write(target, data, options);
      }) as typeof fs.writeFileSync;
      syncBuiltinESMExports();
      setHeaderOverrides(next);
    } finally {
      fs.writeFileSync = write;
      syncBuiltinESMExports();
    }
    expect(duringWrite).toEqual(previous);
    expect(JSON.parse(fs.readFileSync(file, 'utf8'))).toEqual(next);
  });

  // ─── Test 1: CF-Connecting-IP used for geolocation with CF-Ray ──

  test('dbip provider resolves country from CF-Connecting-IP when CF-Ray present', async ({ page, context }) => {
    // Simulate a trusted edge, with its CF headers:
    // CF-Connecting-IP is the visitor's real IP (8.8.8.8 = US)
    setHeaderOverrides({
      'REMOTE_ADDR': '173.245.48.1',
      'CF-Ray': 'test-e2e-issue-150-a',
      'CF-Connecting-IP': '8.8.8.8',
    });

    const marker = `cf-ip-fix-${Date.now()}`;
    await page.goto(`/?p=${marker}`);

    const stat = await waitForStat(marker);
    expect(stat).toBeTruthy();
    // Without the fix: REMOTE_ADDR is 127.0.0.1 → country is empty/unknown
    // With the fix: getCfClientIp() returns 8.8.8.8 → DB-IP resolves to 'us'
    expect(stat!.country).toBe('us');
  });

  // ─── Test 2: CF-Connecting-IP ignored without CF-Ray (anti-spoof) ─

  test('forged CF-Ray and client IP ignored on a direct connection', async ({ page, context }) => {
    // Forged CF headers from a direct connection must be ignored.
    setHeaderOverrides({
      'CF-Connecting-IP': '8.8.8.8',
      'CF-Ray': 'forged-ray',
      'REMOTE_ADDR': '127.0.0.1',
    });

    const marker = `cf-spoof-${Date.now()}`;
    await page.goto(`/?p=${marker}`);
    // Give tracking time to complete — stat may or may not exist for private IPs
    await new Promise((r) => setTimeout(r, 3000));

    const stat = await getLatestStat(marker);
    // An untrusted connecting peer cannot authenticate CF headers.
    // REMOTE_ADDR (127.0.0.1) is a private IP → no geolocation match
    if (stat) {
      expect(stat.country).not.toBe('us');
    }
  });

  // ─── Test 3: Different public IP resolves to expected country ─────

  test('CF-Connecting-IP with German IP resolves to DE', async ({ page, context }) => {
    // 5.9.49.12 is a Hetzner IP in Germany
    setHeaderOverrides({
      'REMOTE_ADDR': '173.245.48.1',
      'CF-Ray': 'test-e2e-issue-150-de',
      'CF-Connecting-IP': '5.9.49.12',
    });

    const marker = `cf-ip-de-${Date.now()}`;
    await page.goto(`/?p=${marker}`);

    const stat = await waitForStat(marker);
    expect(stat).toBeTruthy();
    expect(stat!.country).toBe('de');
  });

  // ─── Test 4: IPv6 CF-Connecting-IP resolves country ──────────────

  test('IPv6 CF-Connecting-IP resolves country when CF-Ray present', async ({ page, context }) => {
    // This public IPv6 resolver is covered by the installed database.
    setHeaderOverrides({
      'REMOTE_ADDR': '173.245.48.1',
      'CF-Ray': 'test-e2e-issue-150-ipv6',
      'CF-Connecting-IP': '2001:4860:4860::8888',
    });

    const marker = `cf-ipv6-${Date.now()}`;
    await page.goto(`/?p=${marker}`);

    const stat = await waitForStat(marker);
    expect(stat).toBeTruthy();
    // Exact location depends on the database version.
    expect(stat!.country).toBeTruthy();
    expect(stat!.country).not.toBe('');
  });

  // ─── Test 5: Multiple proxy hops — first IP in X-Forwarded-For ──

  test('multiple proxy hops: verified Cloudflare client wins over forged X-Forwarded-For', async ({ page, context }) => {
    // When behind Cloudflare with multiple proxy hops, X-Forwarded-For
    // contains a chain: original client, proxy1, proxy2, ...
    // The trusted CF client address must win over a forged chain.
    setHeaderOverrides({
      'REMOTE_ADDR': '173.245.48.1',
      'CF-Ray': 'test-e2e-issue-150-xff',
      'CF-Connecting-IP': '8.8.8.8',
      'X-Forwarded-For': '1.1.1.1, 10.0.0.1',
    });

    const marker = `cf-xff-${Date.now()}`;
    await page.goto(`/?p=${marker}`);

    const stat = await waitForStat(marker);
    expect(stat).toBeTruthy();
    expect(stat!.country).toBe('us');
  });
});
