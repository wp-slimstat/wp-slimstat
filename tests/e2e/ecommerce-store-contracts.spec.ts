import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { runWordPressFixture } from './helpers/chart';
import { requireProBooted } from './helpers/pro-state';

for (const name of ['overview', 'upgrade']) {
  test(`Store ${name} contracts preserve real SQL, money and privacy @woocommerce`, async ({ page }) => {
    test.setTimeout(120_000);
    if (name === 'overview') await requireProBooted(page);
    const path = new URL(`../Integration/ecommerce-store-${name}-mysql.php`, import.meta.url);
    const result = JSON.parse(runWordPressFixture(readFileSync(path, 'utf8')));
    expect(result.result).toBe('pass');
    expect(Object.keys(result.checks).length).toBeGreaterThanOrEqual(name === 'overview' ? 22 : 9);
  });
}
