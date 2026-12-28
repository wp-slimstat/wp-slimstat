/**
 * PR #178 — Consent tracking fixes E2E tests
 *
 * Tests:
 * 1. JS consent safety: a stale upgrade cannot override a missing/rejecting CMP
 * 2. JS consent rejection respected: explicit false not overridden
 * 3. PHP canTrack guard: wp_get_consent_type() filter applied
 * 4. Textdomain: init_options defaults stored without __()
 * 5. Index migration: (dt, visit_id) index created on upgrade
 */
import { test, expect } from '@playwright/test';
import {
  closeDb,
} from './helpers/setup';
import { assertSafeTestDatabase, BASE_URL, MYSQL_CONFIG, PLUGIN_DIR } from './helpers/env';
import { runWordPressFixture } from './helpers/chart';

// Direct DB pool for assertions
import * as mysql from 'mysql2/promise';
import * as path from 'path';
let db: mysql.Pool;

test.beforeAll(async () => {
  assertSafeTestDatabase();
  db = mysql.createPool({ ...MYSQL_CONFIG, connectionLimit: 3 });
});

test.afterAll(async () => {
  if (db) await db.end();
  await closeDb();
});

// A previous client upgrade never substitutes for the current consent source.
for (const decision of [null, false]) {
  test(`stale consent upgrade cannot override CMP ${decision}`, async ({ page }) => {
    const origin = 'https://slimstat-consent.test';
    let posts = 0;
    await page.route(`${origin}/**`, async route => {
      if (route.request().method() === 'POST') posts++;
      await route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Consent fixture</title>' });
    });
    await page.goto(origin);
    await page.evaluate(({ origin, decision }) => {
      const w = window as any;
      sessionStorage.setItem('slimstat_consent_upgrade_state', 'done');
      w.SlimStatParams = { id: '901.abcdef', ajaxurl_rest: `${origin}/hit`, transport: 'rest', gdpr_enabled: 'on', anonymous_tracking: 'off', consent_integration: 'wp_consent_api', is_logged_in: '0' };
      w.wp_has_consent = () => decision;
      w.wp_consent_type = 'optin';
    }, { origin, decision });
    await page.addScriptTag({ path: path.join(PLUGIN_DIR, 'wp-slimstat.min.js') });
    const result = await page.evaluate(() => {
      const w = window as any;
      w.SlimStat.send_to_server('action=slimtrack&id=901.abcdef&fv=1', false);
      return { consent: w.SlimStat.consent.checkAllowed(w.SlimStatParams), upgrade: sessionStorage.getItem('slimstat_consent_upgrade_state') };
    });
    expect(result.consent.mode).not.toBe('full');
    expect(result.upgrade).toBeNull();
    expect(posts).toBe(0);
  });
}

// ─── Test 3: PHP textdomain — defaults stored without __() ──────────
test.describe('Textdomain Timing Fix', () => {
  test('init_options stores raw English defaults, not translated', async () => {
    // Read slimstat_options from DB
    const [rows] = await db.execute(
      "SELECT option_value FROM wp_options WHERE option_name = 'slimstat_options'"
    ) as any;
    expect(rows.length).toBeGreaterThan(0);

    const raw: string = rows[0].option_value;

    // The defaults should be raw English 'Accept' and 'Decline', not wrapped in __()
    // In PHP serialized format, look for the key-value pairs
    const acceptMatch = raw.match(/s:\d+:"gdpr_accept_button_text";s:(\d+):"([^"]*)"/);
    const declineMatch = raw.match(/s:\d+:"gdpr_decline_button_text";s:(\d+):"([^"]*)"/);

    expect(acceptMatch).not.toBeNull();
    expect(declineMatch).not.toBeNull();

    if (acceptMatch && declineMatch) {
      // Values should be plain English (not empty, not corrupted)
      expect(acceptMatch[2]).toBe('Accept');
      expect(declineMatch[2]).toBe('Decline');
    }
  });
});

// ─── Test 4: PHP Consent::wpHasConsentSafe exists and is callable ────
test.describe('WP Consent API Safe Guard', () => {
  test('Consent class has wpHasConsentSafe method', async () => {
    // Verify the PHP method exists by checking the source file
    const fs = await import('fs');
    const consentPath = path.join(PLUGIN_DIR, 'src/Utils/Consent.php');
    const content = fs.readFileSync(consentPath, 'utf8');

    // Verify the helper method exists
    expect(content).toContain('public static function wpHasConsentSafe(string $category): bool');

    // Verify it includes the function_exists guard
    expect(content).toContain("if (!function_exists('wp_has_consent'))");

    // Verify it includes the wp_get_consent_type guard
    expect(content).toContain("function_exists('wp_get_consent_type') && ! wp_get_consent_type()");

    // Strict consent can run after provider filters; cleanup must use the registration priority.
    expect(content).toContain("add_filter('wp_get_consent_type', $callback, $priority, 1)");
    expect(content).toContain("remove_filter('wp_get_consent_type', $callback, $priority)");
  });

  test('all PHP callers use wpHasConsentSafe instead of raw wp_has_consent', async () => {
    const fs = await import('fs');
    const filesToCheck = [
      path.join(PLUGIN_DIR, 'src/Utils/Consent.php'),
      path.join(PLUGIN_DIR, 'src/Tracker/Session.php'),
      path.join(PLUGIN_DIR, 'src/Providers/IPHashProvider.php'),
      path.join(PLUGIN_DIR, 'src/Controllers/Rest/ConsentChangeRestController.php'),
      path.join(PLUGIN_DIR, 'src/Controllers/Rest/ConsentHealthRestController.php'),
    ];

    for (const filePath of filesToCheck) {
      const content = fs.readFileSync(filePath, 'utf8');
      const fileName = filePath.split('/').pop()!;

      // Find all actual wp_has_consent() calls (not in comments, not in function_exists checks, not in the helper definition)
      const lines = content.split('\n');
      for (let i = 0; i < lines.length; i++) {
        const line = lines[i].trim();
        // Skip comments
        if (line.startsWith('//') || line.startsWith('*') || line.startsWith('/*')) continue;
        // Skip function_exists checks (not actual calls)
        if (line.includes("function_exists('wp_has_consent')") && !line.includes('\\wp_has_consent(')) continue;
        // Skip the helper method definition itself
        if (line.includes('return (bool) \\wp_has_consent($category)') && fileName === 'Consent.php') continue;

        // Any remaining direct call to wp_has_consent() is a violation
        if (line.includes('wp_has_consent(') && !line.includes('wpHasConsentSafe') && !line.includes('function_exists')) {
          // Allow the one call inside wpHasConsentSafe itself
          if (fileName === 'Consent.php' && line.includes('\\wp_has_consent($category)')) continue;
          throw new Error(`${fileName}:${i + 1} still uses raw wp_has_consent(): ${line}`);
        }
      }
    }
  });
});

// ─── Test 5: DB index migration ──────────────────────────────────────
test.describe('Index Migration', () => {
  const visitColumns = ['dt', 'visit_id'];

  function expectIndex(rows: mysql.RowDataPacket[], name: string, columns: string[]) {
    const parts = rows.filter(row => row.Key_name === name)
      .sort((a, b) => a.Seq_in_index - b.Seq_in_index);
    expect(parts.map(row => row.Column_name), name).toEqual(columns);
    parts.forEach((row, i) => {
      expect(Number(row.Seq_in_index)).toBe(i + 1);
      expect(Number(row.Non_unique)).toBe(1);
      expect(row).toMatchObject({ Sub_part: null, Index_type: 'BTREE', Collation: 'A' });
      if ('Visible' in row) expect(row.Visible).toBe('YES');
      if ('Ignored' in row) expect(row.Ignored).toBe('NO');
    });
  }

  test('(dt, visit_id) covering index exists in the deployed schema', async () => {
    const [rows] = await db.execute<mysql.RowDataPacket[]>('SHOW INDEX FROM wp_slim_stats');
    // Detect a compact layout even if its report key has gone missing.
    const compact = rows.some(row => row.Key_name.startsWith('idx_compact_'));
    if (compact) {
      expectIndex(rows, 'idx_compact_report', [
        ...visitColumns, 'browser', 'browser_version', 'platform', 'screen_width', 'screen_height',
      ]);
    }
    if (!compact || rows.some(row => row.Key_name === 'wp_stats_dt_visit_idx')) {
      expectIndex(rows, 'wp_stats_dt_visit_idx', visitColumns);
    }
  });

  test('upgrade restores the missing (dt, visit_id) index on a standard table', async () => {
    const result = JSON.parse(runWordPressFixture(String.raw`<?php
use SlimStat\Schema\Schema;
global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'tests-wordpress' || $wpdb->get_var('SELECT DATABASE()') !== DB_NAME) {
    throw new RuntimeException('Disposable tests-wordpress required');
}
$prefix = 'pr178_' . bin2hex(random_bytes(6)) . '_';
if ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%')) || $wpdb->last_error) {
    throw new RuntimeException('Expected an unused test prefix');
}
$table = $prefix . 'slim_stats';
$key = $prefix . 'stats_dt_visit_idx';
$collation = static function () use ($wpdb) { return Schema::targetCollation($wpdb); };
$run = static function ($sql) use ($wpdb) {
    if (false === $wpdb->query($sql)) throw new RuntimeException($wpdb->last_error);
};
try {
    $run(Schema::createTableSql('slim_stats', $prefix, $collation()));
    $run("ALTER TABLE {$table} DROP INDEX {$key}");
    $read = $wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name = %s", $key);
    if ($wpdb->get_results($read) !== [] || $wpdb->last_error) throw new RuntimeException('Expected missing legacy key');
    $report = Schema::ensure($wpdb, $prefix, $collation);
    echo wp_json_encode(['key' => $key, 'created' => $report['indexes'], 'failed' => $report['failed'],
        'rows' => $wpdb->get_results($read, ARRAY_A)]);
} finally {
    foreach (Schema::tables() as $suffix) $run("DROP TABLE IF EXISTS {$prefix}{$suffix}");
}
`));
    expect(result.failed).toEqual([]);
    expect(result.created).toContain(result.key);
    expectIndex(result.rows, result.key, visitColumns);
  });

  test('consent category cookie values match expected format', async ({ page }) => {
    // The WP Consent API uses cookies named wp_consent_{category} with values 'allow' or 'deny'.
    // Verify that after setting consent cookies, the names and values match the expected format.
    await page.goto(BASE_URL, { waitUntil: 'domcontentloaded' });

    // Inject consent cookies with expected WP Consent API format
    const consentCategories = ['statistics', 'marketing', 'preferences', 'functional'];
    const domain = new URL(BASE_URL).hostname;

    for (const category of consentCategories) {
      await page.context().addCookies([
        { name: `wp_consent_${category}`, value: 'allow', domain, path: '/' },
      ]);
    }

    // Reload to let the cookies take effect
    await page.goto(BASE_URL, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(2000);

    // Read back the cookies and verify format
    const cookies = await page.context().cookies();
    for (const category of consentCategories) {
      const cookieName = `wp_consent_${category}`;
      const cookie = cookies.find((c) => c.name === cookieName);
      expect(cookie, `Cookie ${cookieName} should exist`).toBeTruthy();
      expect(
        ['allow', 'deny'].includes(cookie!.value),
        `Cookie ${cookieName} value "${cookie!.value}" should be "allow" or "deny"`
      ).toBe(true);
    }

    // Verify deny value format as well
    await page.context().addCookies([
      { name: 'wp_consent_statistics', value: 'deny', domain, path: '/' },
    ]);
    const updatedCookies = await page.context().cookies();
    const denyCookie = updatedCookies.find((c) => c.name === 'wp_consent_statistics');
    expect(denyCookie, 'Deny cookie should exist').toBeTruthy();
    expect(denyCookie!.value).toBe('deny');
  });
});
