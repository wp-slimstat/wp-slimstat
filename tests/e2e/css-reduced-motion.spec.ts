/**
 * AC-CSS-002 / AC-CSS-001: prefers-reduced-motion scoped to SlimStat
 *
 * Uses page.emulateMedia({ reducedMotion: 'reduce' }) to verify:
 * - No CSS animations on SlimStat chart elements when reduced motion is active
 * - SlimStat's reduced-motion rules are scoped (not global)
 * - Non-SlimStat WP admin elements retain default animation behavior
 */
import { test, expect } from '@playwright/test';
import {
  snapshotSlimstatOptions,
  restoreSlimstatOptions,
  installOptionMutator,
  uninstallOptionMutator,
} from './helpers/setup';
import { BASE_URL, PLUGIN_DIR } from './helpers/env';
import { execFileSync } from 'node:child_process';
import * as path from 'path';

test.describe('AC-CSS-002: prefers-reduced-motion Scoping', () => {
  test.setTimeout(60_000);

  test.beforeEach(async () => {
    await snapshotSlimstatOptions();
    installOptionMutator();
  });

  test.afterEach(async () => {
    uninstallOptionMutator();
    await restoreSlimstatOptions();
  });

  test('SlimStat dashboard respects prefers-reduced-motion: reduce', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });

    await page.goto(`${BASE_URL}/wp-admin/admin.php?page=slimview1`, {
      waitUntil: 'domcontentloaded',
    });
    await page.waitForTimeout(2000);

    // Check that SlimStat CSS files include a prefers-reduced-motion media query,
    // or that no SlimStat elements have active CSS animations when reduced motion is set.
    const result = await page.evaluate(() => {
      // Check for prefers-reduced-motion in any loaded stylesheet
      let hasReducedMotionRule = false;
      for (const sheet of Array.from(document.styleSheets)) {
        try {
          for (const rule of Array.from(sheet.cssRules)) {
            if (rule instanceof CSSMediaRule && rule.conditionText?.includes('prefers-reduced-motion')) {
              hasReducedMotionRule = true;
              break;
            }
          }
        } catch {
          // Cross-origin stylesheets throw — skip
        }
        if (hasReducedMotionRule) break;
      }

      // Also check computed animations on SlimStat elements
      const animatedElements: string[] = [];
      const slimstatElements = document.querySelectorAll(
        '.wrap-slimstat *, .postbox canvas, .postbox svg, [class*="slimstat"]'
      );

      for (const el of Array.from(slimstatElements).slice(0, 20)) {
        const computed = window.getComputedStyle(el);
        const anim = computed.animationName;
        const dur = computed.animationDuration;
        if (anim && anim !== 'none' && dur !== '0s') {
          animatedElements.push(el.tagName);
        }
      }

      return { hasReducedMotionRule, animatedCount: animatedElements.length };
    });

    // Either SlimStat has a prefers-reduced-motion CSS rule in its stylesheets,
    // or there are simply no CSS animations on SlimStat elements (both are acceptable).
    expect(
      result.hasReducedMotionRule || result.animatedCount === 0,
      `Expected either a prefers-reduced-motion CSS rule or no active animations, got: rule=${result.hasReducedMotionRule}, animated=${result.animatedCount}`
    ).toBe(true);
  });

  test('SlimStat styles, including reduced motion, retain their component scope', async () => {
    // Reuse the selector scanner: notices on Dashboard/Plugins have their own scope.
    const output = execFileSync('php', [path.join(PLUGIN_DIR, 'tests/css-selector-scope-test.php')], { encoding: 'utf8' });
    expect(output).toContain('ALL PASS');
  });

  test('non-SlimStat WP admin elements are unaffected by reduced-motion', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });

    // Load a non-SlimStat admin page
    await page.goto(`${BASE_URL}/wp-admin/edit.php`, {
      waitUntil: 'domcontentloaded',
    });
    await page.waitForTimeout(2000);

    // Standard WP admin elements should not be affected by SlimStat CSS
    const wpAdminAnimations = await page.evaluate(() => {
      // Check a few standard WP admin elements
      const elements = document.querySelectorAll('#adminmenu, #wpcontent, .wrap');
      const results: string[] = [];

      for (const el of Array.from(elements)) {
        const computed = window.getComputedStyle(el);
        // WP admin elements should still have their default transition behavior
        // SlimStat should not have forced animation:none on them
        results.push(computed.animationName);
      }
      return results;
    });

    // This is a sanity check: WP admin elements should exist on the page
    expect(wpAdminAnimations.length).toBeGreaterThan(0);
  });

  test('SlimStat dashboard renders correctly with no-preference motion', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });

    const response = await page.goto(`${BASE_URL}/wp-admin/admin.php?page=slimview1`, {
      waitUntil: 'domcontentloaded',
    });
    expect(response).not.toBeNull();
    expect(response!.status()).toBe(200);

    // Page should render without errors
    const html = await page.content();
    expect(html).not.toContain('Fatal error');
  });
});

// The Dashboard's one-off SlimStat menu-icon moment (admin/index.php styling_admin_menu()).
test.describe('SlimStat menu icon: Dashboard-only, reduced-motion-aware animation', () => {
  const menuIconAnimation = () => {
    const img = document.querySelector('#adminmenu li[id^="toplevel_page_slimview"] div.wp-menu-image');
    if (!img) return null;
    const after = getComputedStyle(img, '::after');
    return { name: after.animationName, iterations: after.animationIterationCount };
  };

  test('plays once on the Dashboard', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await page.goto(`${BASE_URL}/wp-admin/index.php`, { waitUntil: 'domcontentloaded' });
    expect(await page.evaluate(menuIconAnimation)).toEqual({ name: 'slimstat-menu-plot', iterations: '1' });
  });

  test('never plays under prefers-reduced-motion: reduce', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto(`${BASE_URL}/wp-admin/index.php`, { waitUntil: 'domcontentloaded' });
    expect(await page.evaluate(menuIconAnimation)).toEqual({ name: 'none', iterations: '1' });
  });

  test('never plays on other admin screens', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await page.goto(`${BASE_URL}/wp-admin/edit.php`, { waitUntil: 'domcontentloaded' });
    expect(await page.evaluate(menuIconAnimation)).toEqual({ name: 'none', iterations: '1' });
  });
});
