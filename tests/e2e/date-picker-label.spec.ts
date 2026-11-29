/**
 * Date picker regressions from the 2026-10-04 screenshot audit.
 *
 * - A from/to range that equals a preset is named after it: the button and the
 *   highlighted preset agree (it once read "Custom Range" beside a highlighted "Last 28 Days").
 * - Dates follow the WordPress date format, not a fixed DD/MM/YYYY.
 * - Clear cache is a footer action, not an entry in the preset list.
 *
 * Read-only: navigation only, no rows written.
 */
import { test, expect } from '@playwright/test';
import { BASE_URL } from './helpers/env';

const OVERVIEW = `${BASE_URL}/wp-admin/admin.php?page=slimview2`;

for (const [day, preset] of [[15, 'Last 28 days'], [28, 'Last 28 days'], [30, 'Last 30 days']] as const) {
test(`URL preset agrees with its highlighted range on day ${day}: ${preset}`, async ({ page }) => {
  await page.clock.setFixedTime(new Date(`2026-10-${day}T12:00:00Z`));
  await page.goto(OVERVIEW);
  await page.waitForFunction(() => Boolean((window as any).jQuery?.('.slimstat-date-range-input').data('daterangepicker')));
  const range = await page.evaluate((preset) => {
    const picker = (window as any).jQuery('.slimstat-date-range-input').data('daterangepicker');
    const [start, end] = picker.ranges[preset];
    const format = (window as any).SlimStatDatePicker.options.date_format;
    sessionStorage.clear();
    return { from: start.format('YYYY-MM-DD'), to: end.format('YYYY-MM-DD'), label: `${preset} ${start.format(format)} – ${end.format(format)}`, format };
  }, preset);
  expect(range.format, 'the WordPress date format reaches the picker').not.toBe('DD/MM/YYYY');

  await page.goto(`${OVERVIEW}&from=${range.from}&to=${range.to}`);
  await page.waitForFunction(() => Boolean((window as any).jQuery?.('.slimstat-date-range-input').data('daterangepicker')));
  const label = page.locator('.slimstat-date-range-btn .date-label');
  await expect.poll(async () => (await label.textContent())?.replace(/[\u2068\u2069]/g, '')).toBe(range.label);
  await expect(label).not.toHaveText(/\d{2}\/\d{2}\/\d{4}/);

  await page.locator('.slimstat-date-range-btn').click();
  const picker = page.locator('.slimstat-daterangepicker:visible');
  await expect(picker.locator('.ranges li.active')).toHaveText(preset);
  await expect(picker.locator('.slimstat-clear-cache-wrap #slimstat-clear-cache')).toHaveText('Clear cache');
  await expect(picker.locator('.ranges #slimstat-clear-cache')).toHaveCount(0);
  // A text link, not a blue outline button in a red picker (QA D10).
  const look = await picker.locator('#slimstat-clear-cache').evaluate((b) => {
    const cs = getComputedStyle(b);
    return { border: cs.borderTopWidth, background: cs.backgroundColor, rgb: (cs.color.match(/\d+/g) || []).slice(0, 3).map(Number) };
  });
  expect([look.border, look.background]).toEqual(['0px', 'rgba(0, 0, 0, 0)']);
  expect(look.rgb[2], 'Clear cache is not link blue').toBeLessThanOrEqual(Math.max(look.rgb[0], look.rgb[1]));
});
}

test('a custom range keeps its label, highlight and calendar controls', async ({ page }) => {
  await page.clock.setFixedTime(new Date('2026-10-28T12:00:00Z'));
  await page.goto(`${OVERVIEW}&from=2026-10-03&to=2026-10-09`);
  await page.waitForFunction(() => Boolean((window as any).jQuery?.('.slimstat-date-range-input').data('daterangepicker')));
  await expect(page.locator('.slimstat-date-range-btn .date-label')).toContainText('Custom range');
  await page.locator('.slimstat-date-range-btn').click();
  const picker = page.locator('.slimstat-daterangepicker:visible');
  await expect(picker.locator('.ranges li.active')).toHaveText('Custom range');
  await expect(picker.locator('.drp-calendar.left')).toBeVisible();
  await expect(picker.locator('.applyBtn')).toBeVisible();
  const contrasts = await picker.locator('thead tr:last-child th, td.off:not(.disabled)').evaluateAll(cells => {
    const luminance = (color: string) => color.match(/[\d.]+/g)!.slice(0, 3).map(Number)
      .map(v => v / 255).map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
      .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    return cells.map(cell => {
      const fg = luminance(getComputedStyle(cell).color);
      const bg = luminance(getComputedStyle(cell.closest('.calendar-table')!).backgroundColor);
      return (Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05);
    });
  });
  expect(contrasts.length).toBeGreaterThan(0);
  expect(Math.min(...contrasts)).toBeGreaterThanOrEqual(4.5);
});

test('keyboard users can choose, edit and apply a custom date range', async ({ page, browserName }) => {
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  // WebKit on macOS uses Option-Tab to include native buttons in keyboard navigation.
  const tab = browserName === 'webkit' && process.platform === 'darwin' ? 'Alt+Tab' : 'Tab';
  await page.goto(OVERVIEW);
  const toggle = page.locator('.slimstat-date-range-btn');
  await toggle.focus();
  await page.keyboard.press('Enter');
  const picker = page.locator('.slimstat-daterangepicker:visible');
  await expect(picker.getByRole('listitem').first().getByRole('button', { name: 'Today', exact: true })).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(picker.getByRole('button', { name: 'Custom range', exact: true })).toBeFocused();
  await page.keyboard.press(' ');
  const start = picker.getByLabel('Start date', { exact: true });
  const end = picker.getByLabel('End date', { exact: true });
  await expect(start).toBeFocused();
  await start.fill('2000-01-01');
  await start.press(tab);
  await end.fill('2000-01-31');
  await end.press(tab);
  const apply = picker.getByRole('button', { name: 'Apply', exact: true });
  for (let i = 0; i < 12 && !(await apply.evaluate(e => e === document.activeElement)); i++) {
    await page.keyboard.press(tab);
  }
  await expect(apply).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/from=2000-01-01&to=2000-01-31&type=custom/);
  await page.waitForLoadState('domcontentloaded');
  await expect(toggle).toContainText('2000');
  await toggle.focus();
  await page.keyboard.press('Enter');
  await page.keyboard.press('End');
  await expect(picker.getByRole('button', { name: 'Custom range', exact: true })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(toggle).toBeFocused();
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  expect(errors).toEqual([]);
});

test('clicking a preset applies that preset without a calendar error', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.goto(OVERVIEW);
  await page.locator('.slimstat-date-range-btn').click();
  await page.locator('.slimstat-daterangepicker:visible').getByRole('button', { name: 'Yesterday', exact: true }).click();
  await expect(page).toHaveURL(/type=yesterday/);
  expect(errors).toEqual([]);
});

test('pointer calendar selection keeps the date fields in sync while the end date is pending', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.goto(`${OVERVIEW}&from=2000-01-01&to=2000-01-31`);
  await page.locator('.slimstat-date-range-btn').click();
  const picker = page.locator('.slimstat-daterangepicker:visible');
  const days = picker.locator('.drp-calendar.left td.available:not(.off)');
  await days.filter({ hasText: /^10$/ }).click();
  await expect(picker.getByLabel('Start date', { exact: true })).toHaveValue('2000-01-10');
  await expect(picker.getByLabel('End date', { exact: true })).toHaveValue('');
  await expect(picker.locator('.applyBtn')).toBeDisabled();
  await days.filter({ hasText: /^12$/ }).click();
  await expect(picker.getByLabel('End date', { exact: true })).toHaveValue('2000-01-12');
  await picker.locator('.applyBtn').click();
  await expect(page).toHaveURL(/from=2000-01-10&to=2000-01-12&type=custom/);
  expect(errors).toEqual([]);
});

test('custom date fields reject reversed or future ranges and recover after correction', async ({ page }) => {
  await page.clock.setFixedTime(new Date('2026-10-28T12:00:00Z'));
  await page.goto(`${OVERVIEW}&from=2026-10-03&to=2026-10-09`);
  await page.locator('.slimstat-date-range-btn').click();
  const picker = page.locator('.slimstat-daterangepicker:visible');
  const start = picker.getByLabel('Start date', { exact: true });
  const end = picker.getByLabel('End date', { exact: true });
  const apply = picker.getByRole('button', { name: 'Apply', exact: true });
  await end.fill('2000-01-31');
  await end.press('Tab');
  await expect(apply).toBeDisabled();
  await start.fill('2000-01-01');
  await start.press('Tab');
  await expect(apply).toBeEnabled();
  await end.fill('2099-01-31');
  await end.press('Tab');
  await expect(apply).toBeDisabled();
  await end.fill('2000-01-31');
  await end.press('Tab');
  await expect(apply).toBeEnabled();
  for (const dir of ['ltr', 'rtl']) {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.evaluate(dir => document.documentElement.dir = dir, dir);
    await page.waitForTimeout(50);
    const box = (await picker.boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(391);
    // CSS fractional pixels round scrollWidth and clientWidth independently.
    expect(await picker.evaluate(e => e.scrollWidth - e.clientWidth)).toBeLessThanOrEqual(1);
    const action = (await apply.boundingBox())!;
    expect(action.y + action.height).toBeLessThanOrEqual(844);
    expect(await apply.evaluate(e => {
      const rect = e.getBoundingClientRect();
      return document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2) === e;
    })).toBe(true);
  }
  await apply.click();
  await expect(page).toHaveURL(/from=2000-01-01&to=2000-01-31&type=custom/);
});

test('phone users can scroll to and select the last calendar row above the fixed actions', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`${OVERVIEW}&from=2026-10-01&to=2026-10-03`);
  await page.locator('.slimstat-date-range-btn').click();
  const picker = page.locator('.slimstat-daterangepicker:visible');
  await picker.getByRole('button', { name: 'Custom range', exact: true }).click();
  await picker.locator('.drp-calendar.left').hover();
  await page.mouse.wheel(0, 350);
  const lastDay = picker.locator('.drp-calendar.left td.available:not(.off)').filter({ hasText: /^31$/ });
  await lastDay.click();
  await expect(picker.getByLabel('Start date', { exact: true })).toHaveValue('2026-10-31');
  await expect(picker.getByRole('button', { name: 'Cancel', exact: true })).toBeInViewport();
  await picker.getByRole('button', { name: 'Cancel', exact: true }).click();
});
