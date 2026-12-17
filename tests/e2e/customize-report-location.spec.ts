import { test, expect, type Locator } from '@playwright/test';

test('a report can move to Inactive and back through a labeled native control', async ({ page }) => {
  await page.goto('/wp-admin/admin.php?page=slimlayout');
  const origin = page.locator('#postbox-container-slimview1 .meta-box-sortables');
  const inactive = page.locator('#postbox-container-inactive .meta-box-sortables');
  const ids = (area: Locator) => area.locator(':scope > .postbox').evaluateAll(nodes => nodes.map(n => n.id));
  const initial = { origin: await ids(origin), inactive: await ids(inactive) };
  expect(initial.origin.length).toBeGreaterThan(0);
  const id = initial.origin[initial.origin.length - 1];
  const card = page.locator(`#${id}`);
  const move = card.locator('select.slimstat-report-location');
  await expect(move).toHaveAccessibleName(/^Move .+ to$/);
  const choose = async (destination: string) => {
    const saved = page.waitForResponse(r => r.url().includes('admin-ajax.php') && (r.request().postData() || '').includes('action=meta-box-order'));
    await move.selectOption(destination);
    expect((await saved).ok()).toBe(true);
    await page.reload();
    await expect(page.locator(`#postbox-container-${destination} #${id}`)).toBeVisible();
    await expect(move).toHaveValue(destination);
  };
  try {
    await choose('inactive');
  } finally {
    if (await inactive.locator(`#${id}`).count()) await choose('slimview1');
  }
  expect(await ids(origin)).toEqual(initial.origin);
  expect(await ids(inactive)).toEqual(initial.inactive);
});
