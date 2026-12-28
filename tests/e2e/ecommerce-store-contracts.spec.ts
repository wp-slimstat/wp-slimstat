import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { runWordPressFixture } from './helpers/chart';

for (const name of ['overview', 'queries', 'upgrade']) {
  test(`Store ${name} contracts preserve real SQL, money and privacy @woocommerce`, async () => {
    // All bring their own orders and set the license state they need, so no lane may skip them.
    test.setTimeout(300_000);
    const path = new URL(`../Integration/ecommerce-store-${name}-mysql.php`, import.meta.url);
    const result = JSON.parse(runWordPressFixture(readFileSync(path, 'utf8'), 280_000));
    expect(result.result).toBe('pass');
    expect(Object.keys(result.checks).length).toBeGreaterThanOrEqual(name === 'overview' ? 22 : 9);
  });
}
