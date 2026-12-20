/**
 * E2E QA — Access Log colour legend (#impeccable: legend clarity).
 *
 * The legend's 5 colour swatches used to strand on the far side of the row from
 * their labels (the global .little-color-box float:left detached them). Each
 * swatch is now grouped with its label inside .slimstat-legend-item, with a
 * hover title, laid out as a wrapping flex row.
 *
 * Both describes seed their own current-date rows in the disposable test DB.
 * The legend is intentionally absent when the selected Access Log range is empty.
 */
import { test, expect, Page } from '@playwright/test';
import { BASE_URL } from './helpers/env';
import { getPool, closeDb, clearStatsTable, seedAuthoredPageview, seedPageviews, snapshotSlimstatOptions, restoreSlimstatOptions, setSlimstatOptions } from './helpers/setup';

const SLIMVIEW1 = `${BASE_URL}/wp-admin/admin.php?page=slimview1`;

// label → expected swatch colour (admin.scss is-* rules; gray $grayFive=#f8f8f8,
// bot has no class so it uses the base #eee).
const LEGEND = [
  { label: 'From search result page', rgb: 'rgb(226, 219, 255)' },
  { label: 'Has left comments',       rgb: 'rgb(255, 233, 200)' },
  { label: 'WordPress user',                 rgb: 'rgb(221, 240, 255)' },
  { label: 'Other human',             rgb: 'rgb(248, 248, 248)' },
  { label: 'Bot or crawler',          rgb: 'rgb(238, 238, 238)' },
];

async function openAccessLog(page: Page): Promise<void> {
  await page.goto(SLIMVIEW1, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#slim_p7_02')).toBeVisible({ timeout: 30_000 });
}

test.describe('Access Log colour legend — clarity (seeded)', () => {
  test.setTimeout(60_000);

  test.beforeAll(async () => {
    await snapshotSlimstatOptions();
    await setSlimstatOptions({ ip_lookup_service: 'https://example.invalid/ip/' });
  });
  test.afterAll(async () => {
    try { await restoreSlimstatOptions(); } finally { await closeDb(); }
  });

  test.beforeEach(async () => {
    await clearStatsTable();
    await seedPageviews({ count: 1, resourcePrefix: '/legend-clarity-', baseDt: Math.floor(Date.now() / 1000) });
  });

  test('each swatch is paired with its label, correctly coloured, and titled', async ({ page }) => {
    await openAccessLog(page);
    const legend = page.locator('#slim_p7_02 .slimstat-access-log-legend');
    await expect(legend).toBeVisible();
    await expect(legend.locator('.slimstat-legend-item')).toHaveCount(5);

    for (const { label, rgb } of LEGEND) {
      const item = legend.locator('.slimstat-legend-item', { hasText: label });
      await expect(item).toHaveCount(1);
      const swatch = item.locator('.little-color-box');

      // Colour shown correctly + readable (has a border).
      await expect(swatch).toHaveCSS('background-color', rgb);
      await expect(swatch).toHaveCSS('border-style', 'solid');
      // Tooltip text accurate.
      await expect(swatch).toHaveAttribute('title', label);

      // Adjacency (the fix): swatch sits at the item's left, same row, label follows.
      const sb = await swatch.boundingBox();
      const ib = await item.boundingBox();
      expect(sb).not.toBeNull();
      expect(ib).not.toBeNull();
      expect(sb!.x).toBeLessThan(ib!.x + 16); // swatch is the item's left edge
      expect(ib!.width).toBeGreaterThan(sb!.width + 10); // the label text follows it
      const sMid = sb!.y + sb!.height / 2;
      expect(sMid).toBeGreaterThan(ib!.y - 2);
      expect(sMid).toBeLessThan(ib!.y + ib!.height + 2); // swatch and label share the row
    }
  });

  test('legend wraps cleanly with no overlap at a narrow width', async ({ page }) => {
    await page.setViewportSize({ width: 700, height: 900 });
    await openAccessLog(page);
    const legend = page.locator('#slim_p7_02 .slimstat-access-log-legend');
    const items = legend.locator('.slimstat-legend-item');
    await expect(items).toHaveCount(5);

    // Every item stays intact (swatch + label on one row) and within the legend box.
    const legendBox = await legend.boundingBox();
    const count = await items.count();
    for (let i = 0; i < count; i++) {
      const box = await items.nth(i).boundingBox();
      expect(box).not.toBeNull();
      expect(box!.x).toBeGreaterThanOrEqual(legendBox!.x - 1);
      expect(box!.x + box!.width).toBeLessThanOrEqual(legendBox!.x + legendBox!.width + 1);
    }
  });

  test('visitor filter icons keep usable targets on phones and in RTL', async ({ page }) => {
    await getPool().execute('UPDATE wp_slim_stats SET ip = ? WHERE resource = ?', ['192.0.2.45', '/legend-clarity-0']);
    await openAccessLog(page);
    const icons = page.locator('#slim_p7_02 p.header a.inline-icon');
    await expect(icons).toHaveCount(3);
    const targets = page.locator('#slim_p7_02 a.inline-icon, #slim_p7_02 a.whois, #slim_p7_02 a.slimstat-font-logout');
    await expect(targets).toHaveCount(5);
    for (const width of [1440, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      for (const direction of ['ltr', 'rtl']) {
        await page.evaluate(dir => {
          document.documentElement.dir = dir;
          document.body.classList.toggle('rtl', dir === 'rtl');
        }, direction);
        for (const icon of await targets.all()) {
          // Read both boxes in one frame while direction changes can animate margins.
          const geometry = await icon.evaluate(el => {
            const box = el.getBoundingClientRect(), image = el.querySelector('img')?.getBoundingClientRect();
            return { width: box.width, height: box.height, imageInside: !image || (image.left >= box.left && image.right <= box.right) };
          });
          expect(geometry.width, `${direction} ${width}px target width`).toBeGreaterThanOrEqual(24);
          expect(geometry.height, `${direction} ${width}px target height`).toBeGreaterThanOrEqual(24);
          expect(geometry.imageInside).toBe(true);
        }
      }
    }
    const href = await icons.first().getAttribute('href');
    await icons.first().click({ position: { x: 2, y: 2 } });
    await expect.poll(() => new URL(page.url()).searchParams.get('fs[browser]'))
      .toBe(new URL(href!).searchParams.get('fs[browser]'));
  });
});

test.describe('Access Log row colours — per visitor type (seeds; throwaway DB only)', () => {
  test.setTimeout(60_000);

  test.beforeEach(async () => {
    await clearStatsTable();
    // A logged-in WP user → is-known-user; a commenter (username, no `user:` note)
    // → is-known-visitor; a bot (browser_type=1) and a direct human (browser_type=0).
    await seedAuthoredPageview('e2e_wp_user', '/legend-wp-user'); // username + [user:..] note
    const now = Math.floor(Date.now() / 1000);
    const insert = (cols: Record<string, unknown>) => {
      const keys = Object.keys(cols);
      return getPool().query(
        `INSERT INTO wp_slim_stats (${keys.join(', ')}) VALUES (${keys.map(() => '?').join(', ')})`,
        Object.values(cols),
      );
    };
    await insert({ resource: '/legend-commenter', dt: now - 50, ip: '10.0.0.2', visit_id: 0, browser: 'Chrome', platform: 'Windows', username: 'e2e_commenter', notes: '[ip:10.0.0.2]' });
    await insert({ resource: '/legend-bot', dt: now - 40, ip: '10.0.0.3', visit_id: 0, browser: 'Googlebot', platform: 'Linux', browser_type: 1 });
    await insert({ resource: '/legend-direct', dt: now - 30, ip: '10.0.0.4', visit_id: 0, browser: 'Chrome', platform: 'Windows', browser_type: 0 });
  });

  test.afterAll(async () => {
    await closeDb();
  });

  test('each visitor type gets its matching header highlight colour', async ({ page }) => {
    await openAccessLog(page);
    await expect(page.locator('#slim_p7_02 p.header.is-known-user').filter({ hasText: 'e2e_wp_user' })).toHaveCount(1);   // WP user
    await expect(page.locator('#slim_p7_02 p.header.is-known-visitor').filter({ hasText: 'e2e_commenter' })).toHaveCount(1); // commenter
    await expect(page.locator('#slim_p7_02 p.header.is-direct').filter({ hasText: '10.0.0.4' })).toHaveCount(1);        // direct human
    // The bot row's header carries none of the human/user highlight classes.
    const botRow = page.locator('#slim_p7_02 p.header').filter({ has: page.locator('img[title="Bot/Crawler"]') });
    await expect(botRow).toHaveCount(1);
    await expect(botRow).not.toHaveClass(/is-known-user|is-known-visitor|is-search-engine|is-direct/);
  });
});
