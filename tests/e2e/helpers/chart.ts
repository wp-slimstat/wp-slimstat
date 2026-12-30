/**
 * Shared chart test utilities — single source of truth for chart E2E specs.
 *
 * Provides WP-CLI AJAX simulation, DB seeding, data extractors, and
 * timestamp helpers used across all chart-related test files.
 */
import { execFileSync, execSync } from 'child_process';
import * as fs from 'fs';
import * as path from 'path';
import { clearHeatmapTable, getPool } from './setup';
import { WP_ROOT, PLUGIN_DIR, BASE_URL } from './env';

// ─── Where WP-CLI actually lives ────────────────────────────────────────────
//
// These helpers used to shell out to `wp ... --path="${WP_ROOT}"` unconditionally. That is
// right locally and wrong in CI, where WordPress runs inside wp-env's Docker container and
// the runner has neither a `wp` binary nor a WordPress install at WP_ROOT. Measured on the
// WP 6.4 lane: the first ~25 chart specs died at the harness, before any product assertion,
// with `WP-CLI chart call failed: Command failed: wp eval-file ...`. Each failure counts
// twice (attempt + retry), which hit maxFailures:50 and ABORTED the run with 624 of 748
// specs never executed — while the job still reported success, because the E2E step is
// continue-on-error.
//
// So the call site declares WHAT it wants and this decides HOW to run it.
const WP_CLI_DOCKER_CONTAINER = process.env.WP_CLI_DOCKER_CONTAINER || '';
if (WP_CLI_DOCKER_CONTAINER && !/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/.test(WP_CLI_DOCKER_CONTAINER)) {
  throw new Error('WP_CLI_DOCKER_CONTAINER contains invalid characters');
}
const IN_CONTAINER = process.env.CI === 'true' || process.env.USE_WP_ENV === '1' || Boolean(WP_CLI_DOCKER_CONTAINER);

/** The plugin's mount point inside wp-env's containers (basename of the checkout). */
const CONTAINER_PLUGIN_DIR = '/var/www/html/wp-content/plugins/wp-slimstat';

function wpCli(args: string, timeout = 30_000): string {
  // `--path` is meaningless inside the container (WP is at the image's own root) and
  // required outside it.
  const command = WP_CLI_DOCKER_CONTAINER
    ? `docker exec ${WP_CLI_DOCKER_CONTAINER} wp ${args} --allow-root`
    : IN_CONTAINER
      ? `npx wp-env run tests-cli -- wp ${args}`
      : `wp ${args} --path="${WP_ROOT}"`;

  return execSync(command, { encoding: 'utf8', timeout });
}

/**
 * Write a scratch PHP file and return its host and WP-CLI paths. wp-env sees the mounted
 * plugin path; an explicitly named Docker container receives the file through docker cp.
 */
function writeScratchPhp(name: string, code: string): { hostPath: string; cliPath: string } {
  const dir = path.join(PLUGIN_DIR, 'tests', 'e2e', '.tmp');
  fs.mkdirSync(dir, { recursive: true });

  const hostPath = path.join(dir, name);
  // Admin/report fixtures need the same headroom as wp-admin when WooCommerce is loaded.
  fs.writeFileSync(hostPath, code.replace(/^<\?php\s*/, "<?php\nwp_raise_memory_limit('admin');\n"));

  return {
    hostPath,
    cliPath: WP_CLI_DOCKER_CONTAINER ? `/tmp/${name}` : IN_CONTAINER ? `${CONTAINER_PLUGIN_DIR}/tests/e2e/.tmp/${name}` : hostPath,
  };
}

function runScratchPhp(file: { hostPath: string; cliPath: string }, timeout?: number): string {
  if (WP_CLI_DOCKER_CONTAINER) {
    execFileSync('docker', ['cp', file.hostPath, `${WP_CLI_DOCKER_CONTAINER}:${file.cliPath}`]);
  }
  try {
    return wpCli(`eval-file "${file.cliPath}"`, timeout);
  } finally {
    if (WP_CLI_DOCKER_CONTAINER) {
      execFileSync('docker', ['exec', WP_CLI_DOCKER_CONTAINER, 'rm', '-f', file.cliPath]);
    }
  }
}

/** Execute an isolated WP fixture through the same checked container routing as charts. */
export function runWordPressFixture(code: string, timeout?: number): string {
  const file = writeScratchPhp(`fixture-${process.pid}-${Date.now()}.php`, code);
  try {
    return runScratchPhp(file, timeout);
  } finally {
    fs.unlinkSync(file.hostPath);
  }
}

// ─── HTTP-driven AJAX helpers (used by browser-context specs) ───────────────

/**
 * Fixed past UTC range used by chart AJAX specs. Picked so existing rows
 * (or their absence) don't influence allowlist/validation outcomes.
 *   start: 2026-02-01 00:00 UTC
 *   end:   2026-03-31 23:59 UTC
 */
export const CHART_TEST_RANGE = { start: 1738368000, end: 1743379199 } as const;

/**
 * Obtain a `slimstat_chart_nonce` via the nonce-helper MU plugin.
 * Caller must have installed `nonce-helper-mu-plugin.php` in beforeAll.
 * Auth context is the test runner's WP session (admin, per harness).
 */
export async function getChartNonce(page: import('@playwright/test').Page): Promise<string> {
  const res = await page.request.post(`${BASE_URL}/wp-admin/admin-ajax.php`, {
    form: { action: 'test_create_nonce', nonce_action: 'slimstat_chart_nonce' },
  });
  if (!res.ok()) throw new Error(`test_create_nonce failed: HTTP ${res.status()}`);
  const body = await res.json();
  if (!body?.success || !body?.data?.nonce) {
    throw new Error(`test_create_nonce returned unexpected body: ${JSON.stringify(body)}`);
  }
  return body.data.nonce;
}

// ─── WP-CLI chart AJAX simulation ───────────────────────────────────────────

/**
 * Simulate Chart::ajaxFetchChartData() server-side via WP-CLI eval-file.
 * Returns parsed JSON response with { success, data: { data: { datasets, labels, ... } } }.
 */
export function fetchChartData(startTs: number, endTs: number, granularity: string): any {
  const scratchName = `slimstat-chart-${Date.now()}.php`;
  const phpCode = `<?php
wp_set_current_user(get_users(['role' => 'administrator', 'number' => 1])[0]->ID);

\$_POST['args'] = json_encode([
    'start' => ${startTs},
    'end' => ${endTs},
    'chart_data' => [
        'data1' => 'COUNT(id)',
        'data2' => 'COUNT( DISTINCT ip )',
    ],
]);
\$_POST['granularity'] = '${granularity}';
\$_REQUEST['granularity'] = '${granularity}';
\$_POST['nonce'] = wp_create_nonce('slimstat_chart_nonce');
\$_REQUEST['_ajax_nonce'] = \$_POST['nonce'];

global \$wpdb;
\$wpdb->query("DELETE FROM {\$wpdb->options} WHERE option_name LIKE '_transient_wp_slimstat_%' OR option_name LIKE '_transient_timeout_wp_slimstat_%'");

ob_start();
try {
    \\SlimStat\\Modules\\Chart::ajaxFetchChartData();
} catch (\\Throwable \$e) {
    ob_end_clean();
    echo json_encode(['error' => \$e->getMessage()]);
    exit;
}
\$output = ob_get_clean();
echo \$output;
`;

  const scratch = writeScratchPhp(scratchName, phpCode);

  try {
    const raw = runScratchPhp(scratch);
    const parsed = extractJson(raw);
    if (parsed) return parsed;
    throw new Error(`No JSON in output: ${raw.substring(0, 300)}`);
  } catch (e: any) {
    if (e.stdout) {
      const parsed = extractJson(e.stdout);
      if (parsed) return parsed;
    }
    throw new Error(`WP-CLI chart call failed: ${e.message}`);
  } finally {
    try { fs.unlinkSync(scratch.hostPath); } catch {}
  }
}

/**
 * Extract JSON from WP-CLI output that may contain PHP deprecation warnings.
 */
function extractJson(raw: string): any {
  const start = raw.indexOf('{"success"');
  if (start === -1) return null;
  try {
    return JSON.parse(raw.substring(start));
  } catch {
    let depth = 0;
    for (let i = start; i < raw.length; i++) {
      if (raw[i] === '{') depth++;
      if (raw[i] === '}') depth--;
      if (depth === 0) {
        try { return JSON.parse(raw.substring(start, i + 1)); } catch { return null; }
      }
    }
  }
  return null;
}

// ─── DB helpers ──────────────────────────────────────────────────────────────

/**
 * A "today" timestamp far enough back that Chart's live-end quantisation cannot
 * hide it.
 *
 * Chart::fetchChartData() floors a today-inclusive range end to the previous
 * CACHE_LIVE_BUCKET_SECONDS (60s) boundary before building the WHERE clause, so
 * that the cache key stops moving every second (Chart.php:245-270). The last
 * <60s of the window is therefore invisible **on purpose**. insertRows() spreads
 * `count` rows over `count` seconds, so a seed at now-60 put up to 4 of 5 rows
 * past that floored end whenever the run happened to start in the last three
 * seconds of a minute -- a ~5%-per-run flake that reads as "today shows zero is
 * back" and is nothing of the kind. 300s clears the bucket, the row spread and
 * any clock skew between the runner and the database. Clamp to UTC midnight so
 * the first five minutes do not seed yesterday. Use zero row spacing for these
 * seeds: before 00:01 the quantised live end is midnight itself.
 *
 * Seed "today" with this, never with a raw offset, in any spec that asserts an
 * exact chart total.
 */
export function liveSafeTodayTs(now: number = Math.floor(Date.now() / 1000)): number {
  return Math.max(Math.floor(now / 86400) * 86400, now - 300);
}

/**
 * Insert `count` rows at a specific UTC timestamp, each with a distinct resource.
 * Rows are spaced 1 second apart by default; zero keeps a seed inside a live cutoff.
 */
export async function insertRows(
  timestamp: number,
  count: number,
  label: string,
  userAgent = 'chart-e2e',
  spacingSeconds = 1
): Promise<void> {
  const pool = getPool();
  for (let i = 0; i < count; i++) {
    await pool.execute(
      `INSERT INTO wp_slim_stats (dt, ip, resource, browser, browser_version, platform, language, visit_id, user_agent)
       VALUES (?, '127.0.0.1', ?, 'test', '0', 'test', 'en', 1, ?)`,
      [timestamp + i * spacingSeconds, `/chart-${label}-${i}`, userAgent]
    );
  }
}

/**
 * TRUNCATE wp_slim_stats and clear chart transients.
 *
 * Safety: This is safe only because playwright.config.ts enforces workers=1.
 * Parallel workers would cause data races — do NOT change workers setting.
 */
export async function clearTestData(): Promise<void> {
  await getPool().execute("SET FOREIGN_KEY_CHECKS = 0");
  await getPool().execute("TRUNCATE TABLE wp_slim_stats");
  await getPool().execute("TRUNCATE TABLE wp_slim_events");
  await clearHeatmapTable(getPool());
  await getPool().execute("SET FOREIGN_KEY_CHECKS = 1");
  await getPool().execute(
    "DELETE FROM wp_options WHERE option_name LIKE '_transient_wp_slimstat_%' OR option_name LIKE '_transient_timeout_wp_slimstat_%'"
  );
}

// ─── Data extractors (response structure: data.data.datasets.v1) ─────────────

export function getV1(json: any): number[] {
  return json?.data?.data?.datasets?.v1 ?? [];
}

export function getV1Prev(json: any): number[] {
  return json?.data?.data?.datasets_prev?.v1 ?? [];
}

export function getLabels(json: any): string[] {
  return json?.data?.data?.labels ?? [];
}

export function getPrevLabels(json: any): string[] {
  return json?.data?.data?.prev_labels ?? [];
}

export function sumArr(arr: number[]): number {
  return arr.reduce((a, b) => a + b, 0);
}

/** Convenience: sum of v1 dataset from a chart JSON response */
export function sumV1(json: any): number {
  return sumArr(getV1(json));
}

// ─── Timestamp helpers ───────────────────────────────────────────────────────

/** Get UTC midnight timestamp for a date string: '2026-03-14' → unix timestamp */
export function utcMidnight(dateStr: string): number {
  return Math.floor(new Date(dateStr + 'T00:00:00Z').getTime() / 1000);
}

/** Get UTC timestamp for a datetime string: '2026-03-14 23:59:59' → unix timestamp */
export function utcTimestamp(dateTimeStr: string): number {
  return Math.floor(new Date(dateTimeStr.replace(' ', 'T') + 'Z').getTime() / 1000);
}

/** Get day-of-week name for a timestamp */
export function dayName(ts: number): string {
  return new Date(ts * 1000).toUTCString().split(',')[0];
}

/**
 * Find the most recent day-of-week relative to a timestamp.
 * dayOfWeek: 0=Sunday, 1=Monday, ..., 6=Saturday
 */
export function mostRecentDayOfWeek(dayOfWeek: number, refTs: number): number {
  const refDate = new Date(refTs * 1000);
  const currentDay = refDate.getUTCDay();
  const diff = (currentDay - dayOfWeek + 7) % 7;
  const targetDate = new Date(refDate);
  targetDate.setUTCDate(targetDate.getUTCDate() - diff);
  targetDate.setUTCHours(12, 0, 0, 0);
  return Math.floor(targetDate.getTime() / 1000);
}

// ─── WP option helpers ──────────────────────────────────────────────────────

export function setStartOfWeek(value: number): void {
  wpCli(`option update start_of_week ${value}`, 10_000);
}

export function getStartOfWeek(): number {
  return parseInt(wpCli('option get start_of_week', 10_000).trim(), 10);
}
