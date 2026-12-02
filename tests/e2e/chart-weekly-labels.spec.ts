/**
 * QA R11: the Overview chart by week.
 *
 * - Each week ended on the next week's first day ("Sep 14 - Sep 21", then "Sep 21 - Sep 28").
 * - The 0.3-tension spline overshot: above the real peak, and below 0 into the partial week.
 * - The week still in progress reads as one, not as a week that collapsed.
 *
 * Seed the chart: an empty report correctly renders its empty state without a select.
 */
import { test, expect } from '@playwright/test';
import { BASE_URL } from './helpers/env';
import { clearTestData, insertRows } from './helpers/chart';

test.beforeEach(async () => {
  await clearTestData();
  const now = Math.floor(Date.now() / 1000);
  for (const [days, count] of [[15, 5], [8, 20], [0, 3]]) {
    await insertRows(now - days * 86400, count, `weekly-label-${days}`);
  }
});
test.afterEach(async () => { await clearTestData(); });

test('dashboard weekly labels use their report period and interval controls have a name', async ({ page }) => {
  const warnings: string[] = [];
  page.on('console', message => {
    if (message.type() === 'warning' && /SlimStat: Error processing label/.test(message.text())) warnings.push(message.text());
  });
  await page.addInitScript(() => localStorage.setItem('slimstat_chart_granularity', 'weekly'));
  await page.goto(`${BASE_URL}/wp-admin/index.php`);
  // The Dashboard defers the widget body until its card enters the viewport.
  await page.locator('#slim_p1_01').scrollIntoViewIfNeeded();
  const select = page.locator('#slimstat_granularity_slim_p1_01');
  await select.scrollIntoViewIfNeeded();
  await expect(select).toHaveAccessibleName('Chart interval');
  await expect(select).toHaveValue('weekly');
  await expect.poll(() => page.locator('#slimstat_chart_slim_p1_01').evaluate((canvas: HTMLCanvasElement) => {
    const chart = Chart.getChart(canvas);
    return chart?.scales.x.ticks.map(t => String(t.label)).filter(Boolean) || [];
  })).toEqual(expect.arrayContaining([expect.stringMatching(/^[A-Za-z]+ \d+ - [A-Za-z]+ \d+$/)]));
  expect(warnings).toEqual([]);
});

test('weekly chart: ranges do not overlap, the curve does not overshoot, this week says so', async ({ page }) => {
  // Short enough that the chart starts below the fold, as on an empty install under "Get started".
  await page.setViewportSize({ width: 1280, height: 480 });
  await page.goto(`${BASE_URL}/wp-admin/admin.php?page=slimview2&type=last_28_days`);
  await page.locator('#slim_p1_01').scrollIntoViewIfNeeded();
  await page.locator('select.slimstat-granularity-select').first().selectOption('weekly');
  const canvas = page.locator('canvas[id^="slimstat_chart_"]').first();
  await page.waitForFunction(() => {
    const c = document.querySelector<HTMLCanvasElement>('canvas[id^="slimstat_chart_"]');
    const chart = c && typeof Chart !== 'undefined' && Chart.getChart(c);
    return !!chart && chart.scales.x.ticks.some((t: { label: unknown }) => / - /.test(String(t.label)));
  }, null, { timeout: 20_000 });

  const chart = await canvas.evaluate((c: HTMLCanvasElement) => {
    const ch = Chart.getChart(c)!;
    const last = ch.data.labels!.length - 1;
    const point = ch.getDatasetMeta(0).data[last];
    return {
      ticks: ch.scales.x.ticks.map((t: { value: number; label: unknown }) => ({ i: t.value, label: String(t.label) })),
      curves: ch.data.datasets.filter((d: { tension?: number }) => d.tension).map((d: { cubicInterpolationMode?: string }) => d.cubicInterpolationMode),
      lastPoint: { x: point.x, y: point.y },
    };
  });

  for (let k = 1; k < chart.ticks.length; k++) {
    const [prev, next] = [chart.ticks[k - 1], chart.ticks[k]];
    if (next.i !== prev.i + 1) continue;
    expect(prev.label.split(' - ').pop(), `"${prev.label}" ends where "${next.label}" starts`).not.toBe(next.label.split(' - ')[0]);
  }
  expect(chart.curves.length, 'the line datasets are curved').toBeGreaterThan(0);
  expect(chart.curves.every((mode) => 'monotone' === mode), 'a monotone curve never overshoots its points').toBe(true);

  // The range ends today, so its last week is still in progress.
  // A mouse move outside the viewport reaches no element, so bring the chart in first.
  await canvas.scrollIntoViewIfNeeded();
  const box = (await canvas.boundingBox())!;
  await page.mouse.move(box.x + chart.lastPoint.x, box.y + chart.lastPoint.y);
  await expect(page.locator('th').filter({ hasText: /\(Now\)$/ })).toBeVisible({ timeout: 5_000 });
});
