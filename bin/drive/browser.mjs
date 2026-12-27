import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { createRequire } from 'node:module';
import { Failure, proofDir, ROOT } from './core.mjs';

const require = createRequire(join(ROOT, 'package.json'));

export async function browser(site, positional, flags) {
  let playwright;
  try {
    playwright = require('@playwright/test');
  } catch (err) {
    throw new Failure(`@playwright/test is not installed: ${err.message}`, {
      fix: 'Run `npm install` and `npx playwright install chromium`.',
    });
  }

  const rawPath = positional[0] || '/';
  const targetUrl = /^https?:\/\//i.test(rawPath)
    ? rawPath
    : `${site.url}${rawPath.startsWith('/') ? '' : '/'}${rawPath}`;
  const width = Number(flags.width || 1280);
  const height = Number(flags.height || 900);
  const waitMs = Number(flags['wait-ms'] || 0);
  const asRole = String(flags.as || 'visitor');

  const launch = await playwright.chromium.launch({ headless: true });
  const consoleErrors = [];
  const pageErrors = [];
  const failedRequests = [];
  const matchedRequests = [];

  try {
    const context = await launch.newContext({ viewport: { width, height } });
    const page = await context.newPage();

    page.on('console', (msg) => {
      if (msg.type() === 'error') consoleErrors.push(msg.text());
    });
    page.on('pageerror', (err) => {
      pageErrors.push(err.message);
    });
    page.on('response', (res) => {
      const url = res.url();
      if (res.status() >= 400) {
        failedRequests.push({ status: res.status(), url });
      }
      if (flags['requests-filter'] && url.includes(String(flags['requests-filter']))) {
        matchedRequests.push({ status: res.status(), method: res.request().method(), url });
      }
    });

    if (asRole === 'admin') {
      await page.goto(`${site.url}/wp-login.php`, { waitUntil: 'domcontentloaded', timeout: 30000 });
      await page.fill('#user_login', site.adminUser);
      await page.fill('#user_pass', site.adminPass);
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30000 }),
        page.click('#wp-submit'),
      ]);
      if (page.url().includes('wp-login.php')) {
        throw new Failure('Admin login failed in headless browser', {
          fix: `Verify WP admin credentials for ${site.slug || site.url}.`,
        });
      }
    }

    const nav = await page.goto(targetUrl, { waitUntil: 'networkidle', timeout: 60000 });
    if (flags['wait-selector']) {
      await page.waitForSelector(String(flags['wait-selector']), { timeout: 30000 });
    }
    if (flags['click-role'] && flags['click-name']) {
      await page.getByRole(String(flags['click-role']), { name: String(flags['click-name']) }).first().click();
      await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {});
    } else if (flags.click) {
      await page.locator(String(flags.click)).first().click();
      await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {});
    }
    if (waitMs > 0) {
      await page.waitForTimeout(waitMs);
    }

    let screenshotPath = null;
    if (flags.screenshot) {
      const shotsDir = join(proofDir(), 'screenshots');
      mkdirSync(shotsDir, { recursive: true });
      const safe = String(flags.screenshot).replace(/[^a-zA-Z0-9._-]+/g, '_');
      screenshotPath = join(shotsDir, `${safe}.png`);
      await page.screenshot({ path: screenshotPath, fullPage: Boolean(flags['full-page']) });
    }

    let ariaText = null;
    if (flags.aria) {
      ariaText = await page.locator('body').ariaSnapshot();
    }

    const title = await page.title();
    const finalUrl = page.url();
    const status = nav ? nav.status() : null;
    const ok = status === 200 && consoleErrors.length === 0 && pageErrors.length === 0 && failedRequests.length === 0;

    return {
      ok,
      level: 'L4',
      as: asRole,
      url: finalUrl,
      status,
      title,
      viewport: { width, height },
      consoleErrors,
      pageErrors,
      failedRequests,
      ...(flags['requests-filter'] ? { matchedRequests } : {}),
      ...(screenshotPath ? { screenshot: screenshotPath } : {}),
      ...(ariaText ? { aria: ariaText.slice(0, 4000) } : {}),
    };
  } finally {
    await launch.close();
  }
}
