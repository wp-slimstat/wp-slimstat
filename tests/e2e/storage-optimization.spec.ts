/**
 * Storage optimization screen (Settings → Storage optimization).
 *
 * On a server that cannot use the smaller layout (MariaDB, MySQL before 8.0.13, PHP without
 * pdo_mysql: the default wp-env stack), the page must say why and offer nothing. Elsewhere the
 * spec checks, starts, pauses while a step holds the engine lock, resumes and cancels, then
 * proves nothing is left behind.
 *
 * Regression: Pause pressed while a step was running answered "SlimStat was in the middle of a
 * step" ('busy') instead of waiting for that step. The spec holds the engine's lock, as a
 * running step does, for two seconds while Pause is pressed.
 *
 * afterAll returns the site to the standard layout with no copies, triggers, option or
 * scheduled event, and removes the rows the spec added.
 */
import { test, expect, type Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';
import { fileURLToPath } from 'url';
import { getPool, closeDb, deployMuPlugin } from './helpers/setup';
import { BASE_URL, WP_ROOT } from './helpers/env';

const PAGE = `${BASE_URL}/wp-admin/admin.php?page=slimstat_storage_optimization`;
// Installed here and not by the global setup, so every other spec sees the plugin as released.
const SWITCH = 'compact-storage-mu-plugin.php';
const SWITCH_DEST = path.join(WP_ROOT, 'wp-content', 'mu-plugins', SWITCH);
const SEED = 'e2e-storage-optimization';
// Enough rows that copying lasts several pieces of work, so Pause is still offered.
const MIN_ROWS = 30000;
const LOCK = "CONCAT('slimcompact:', LEFT(SHA2(DATABASE(), 256), 40))";
const IDLE = ['', 'none', 'cancelled', 'complete'];

async function one(sql: string, args: any[] = []): Promise<any> {
  const [rows] = await getPool().query(sql, args) as any;
  return rows[0] ? Object.values(rows[0])[0] : null;
}

async function journal(): Promise<{ phase: string; checkpoint?: any }> {
  const found = await one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wp_slim_storage_journal'");
  if (!Number(found)) return { phase: '' };
  const state = await one('SELECT state FROM wp_slim_storage_journal WHERE id = 1');
  return state ? JSON.parse(state) : { phase: '' };
}

async function leftovers() {
  return {
    copies: Number(await one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'scm\\_%'")),
    triggers: Number(await one("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE LIKE 'wp\\_slim\\_%'")),
    option: Number(await one("SELECT COUNT(*) FROM wp_options WHERE option_name = 'slimstat_storage_operation'")),
    cron: Number(await one("SELECT COUNT(*) FROM wp_options WHERE option_name = 'cron' AND option_value LIKE '%slimstat_storage_optimization_continue%'")),
    compact: Number(await one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wp_slim_stats' AND CREATE_OPTIONS LIKE '%COMPRESSION=%'")),
  };
}

async function waitFor(what: string, ok: (s: any) => boolean, ms: number, every = 100): Promise<any> {
  const end = Date.now() + ms;
  for (;;) {
    const s = await journal();
    if (ok(s)) return s;
    if (Date.now() > end) throw new Error(`never ${what}: ${JSON.stringify(s).slice(0, 300)}`);
    await new Promise(r => setTimeout(r, every));
  }
}

/** Press an action's button, ticking its confirmation boxes. */
async function act(page: Page, action: string): Promise<void> {
  const form = page.locator(`form:has(input[name="storage_action"][value="${action}"])`).first();
  for (const box of await form.locator('input[type="checkbox"]').all()) await box.check();
  await Promise.all([page.waitForLoadState('load'), page.waitForURL(/slimstat_storage_optimization/), form.locator('button[type="submit"]').click()]);
}

async function offered(page: Page): Promise<string[]> {
  return page.locator('form input[name="storage_action"]').evaluateAll(inputs => inputs.map(i => (i as HTMLInputElement).value));
}

/** Back to the standard layout with nothing left over, from whatever state a failure left. */
async function restoreStandard(page: Page): Promise<void> {
  const end = Date.now() + 240_000;
  while (Date.now() < end) {
    await page.goto(PAGE, { waitUntil: 'load' });
    const { phase } = await journal();
    const left = await leftovers();
    if (IDLE.includes(phase) && !left.copies && !left.compact) return;
    const can = await offered(page);
    const next = ['cancel', 'rollback', 'cleanup'].find(a => can.includes(a));
    if (next) await act(page, next);
    else await page.waitForTimeout(3000); // A step is running: the open page drives it.
  }
  throw new Error('the site did not return to the standard layout');
}

test('as released: no menu entry, and the address offers no conversion', async ({ page }) => {
  await page.goto(`${BASE_URL}/wp-admin/admin.php?page=slimview1`, { waitUntil: 'load' });
  await expect(page.locator('#adminmenu a[href*="slimstat_storage_optimization"]')).toHaveCount(0);
  await page.goto(PAGE, { waitUntil: 'load' });
  const text = await page.locator('.wrap').innerText();
  expect(text).toContain('Not available in this version');
  expect(text).not.toMatch(/Fatal error|Warning:|Notice:|database error|disk space\. This is optional/i);
  expect(await offered(page)).toEqual([]);
});

// The conversion itself stays tested while no release offers it: the helper switches it on.
test.describe('Storage optimization screen', () => {
  let available = false;

  test.beforeAll(async ({ browser }) => {
    deployMuPlugin(fileURLToPath(new URL(`./helpers/${SWITCH}`, import.meta.url)), SWITCH_DEST);
    const page = await browser.newPage({ storageState: test.info().project.use.storageState as string });
    await page.goto(PAGE, { waitUntil: 'load' });
    available = !(await page.locator('.wrap').innerText()).includes('Not available on this server');
    if (available) await restoreStandard(page);
    await page.close();
  });

  test.afterAll(async ({ browser }) => {
    test.setTimeout(300_000);
    try {
      if (available) {
        const page = await browser.newPage({ storageState: test.info().project.use.storageState as string });
        await restoreStandard(page);
        await page.close();
        await getPool().query('DELETE FROM wp_slim_stats WHERE notes = ?', [SEED]);
        expect(await leftovers()).toEqual({ copies: 0, triggers: 0, option: 0, cron: 0, compact: 0 });
      }
    } finally {
      fs.rmSync(SWITCH_DEST, { force: true });
      await closeDb();
    }
  });

  test('explains itself and offers only what this server can do', async ({ page }) => {
    await page.goto(PAGE, { waitUntil: 'load' });
    const text = await page.locator('.wrap').innerText();
    expect(text).toContain('Storage optimization');
    expect(text).not.toMatch(/Fatal error|Warning:|Notice:|database error/i);
    if (!available) {
      expect(text).toMatch(/needs MySQL 8\.0\.13 or newer|needs the PHP extension pdo_mysql/);
      expect(text).toContain('The standard layout stays fully supported');
      expect(await offered(page)).toEqual([]);
    } else {
      expect(await offered(page)).toContain('check');
    }
    // Details for support: versions and state only.
    const details = await page.locator('#slimstat-storage-details').inputValue();
    expect(details).toMatch(/^slimstat: /);
    const email = String(await one("SELECT option_value FROM wp_options WHERE option_name = 'admin_email'"));
    const host = new URL(String(await one("SELECT option_value FROM wp_options WHERE option_name = 'siteurl'"))).host;
    expect(details).not.toContain(email);
    expect(details).not.toContain(host);
    await expect(page.locator('#slimstat-storage-copy')).toHaveText('Copy details');
  });

  test('pause waits for a running step, then resume and cancel leave nothing behind', async ({ page }) => {
    test.setTimeout(300_000);
    // A server that cannot use the smaller layout must refuse in plain words and change nothing.
    // That is the whole behaviour there, so it is asserted, not left out.
    if (!available) {
      await page.goto(PAGE, { waitUntil: 'load' });
      expect(await page.locator('.wrap').innerText()).toContain('Not available on this server');
      expect(await offered(page)).toEqual([]);
      expect(IDLE).toContain((await journal()).phase ?? '');
      return;
    }

    const rows = Number(await one('SELECT COUNT(*) FROM wp_slim_stats'));
    if (rows < MIN_ROWS) {
      const conn = await getPool().getConnection();
      try {
        await conn.query('SET SESSION cte_max_recursion_depth = ?', [MIN_ROWS]);
        await conn.query(
          'INSERT INTO wp_slim_stats (resource, notes, dt) WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ?) SELECT CONCAT(?, i), ?, UNIX_TIMESTAMP() - i FROM n',
          [MIN_ROWS - rows, `/${SEED}/`, SEED],
        );
      } finally {
        conn.release();
      }
    }

    await page.goto(PAGE, { waitUntil: 'load' });
    await act(page, 'check');
    const checked = await page.locator('.wrap').innerText();
    // A site the check refuses (database rights, binary log, disk) must say so and offer no Start.
    if (!checked.includes('Ready to start')) {
      expect(checked).toMatch(/Not available on this site|Not enough disk space/);
      expect(await offered(page)).not.toContain('start');
      expect(IDLE).toContain((await journal()).phase ?? '');
      return;
    }
    await expect(page.locator('input[name="confirm_backup"]')).toHaveAttribute('required', '');
    await act(page, 'start');
    await waitFor('copying', s => s.phase === 'copying' && (s.checkpoint?.completed_rows ?? 0) > 0, 120_000, 50);

    // Hold the engine lock, as a running step does, until the Pause request is seen waiting for it.
    // A fixed delay is not enough: on a slow server the request reached the lock after the delay,
    // so a Pause that did not wait at all still passed.
    const conn = await getPool().getConnection();
    try {
      expect(Number(Object.values(((await conn.query(`SELECT GET_LOCK(${LOCK}, 30) AS l`)) as any)[0][0])[0])).toBe(1);
      expect((await journal()).phase).toBe('copying');
      await page.goto(PAGE, { waitUntil: 'load' });
      expect(await offered(page)).toEqual(expect.arrayContaining(['pause', 'cancel']));
      let answered = false;
      const pausing = act(page, 'pause').finally(() => { answered = true; });
      while (!answered && !Number(await one("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE STATE = 'User lock' AND INFO LIKE 'SELECT GET_LOCK(%'"))) {
        await new Promise(r => setTimeout(r, 50));
      }
      await conn.query(`DO RELEASE_LOCK(${LOCK})`);
      await pausing;
    } finally {
      await conn.query(`DO RELEASE_LOCK(${LOCK})`).catch(() => undefined);
      conn.release();
    }
    const paused = await page.locator('.wrap').innerText();
    expect(paused).not.toContain('SlimStat was in the middle of a step');
    expect(paused).toContain('Done.');
    expect(paused).toContain('Paused');
    expect((await journal()).phase).toBe('paused');
    expect(await offered(page)).toEqual(['resume', 'cancel']);

    await act(page, 'resume');
    expect(await page.locator('.wrap').innerText()).toContain('Done.');
    expect((await journal()).phase).not.toBe('paused');

    // Cancel asks first, in the browser and on the server.
    await page.goto(PAGE, { waitUntil: 'load' });
    const cancel = page.locator('form:has(input[name="storage_action"][value="cancel"])');
    await expect(cancel.locator('input[name="confirm_cancel"]')).toHaveAttribute('required', '');
    const nonce = await cancel.locator('input[name="_wpnonce"]').inputValue();
    const before = (await journal()).phase;
    const refused = await page.request.post(PAGE, { form: { _wpnonce: nonce, storage_action: 'cancel' } });
    expect(await refused.text()).toContain('Read the text next to each box and tick it first.');
    expect((await journal()).phase).not.toBe('cancelling');
    expect(['cancelled', 'complete']).not.toContain(before);

    await act(page, 'cancel');
    await waitFor('cancelled', s => s.phase === 'cancelled', 180_000, 500);
    await page.goto(PAGE, { waitUntil: 'load' });
    expect(await page.locator('.wrap').innerText()).toContain('Standard layout in use');
    expect(await leftovers()).toEqual({ copies: 0, triggers: 0, option: 0, cron: 0, compact: 0 });
  });
});
