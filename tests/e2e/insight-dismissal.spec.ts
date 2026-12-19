import { test, expect } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const script = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../admin/assets/js/insight-panel.js');

test.beforeEach(async ({ page }) => {
  await page.clock.install();
  await page.setContent('<label>Editor field<input></label><div class="slimstat-insight" data-action="stats" data-id="0" data-refresh="60" data-nonce="fixture" data-url="/ajax"><div class="slimstat-insight__content">Loading stats</div><p class="slimstat-insight__error" hidden><button data-retry>Retry</button></p></div>');
  await page.evaluate(() => {
    const state = (window as any).dismissal = { requests: 0, aborted: false, complete: () => {} };
    window.fetch = async (_, options) => {
      if ((options!.body as URLSearchParams).get('action') !== 'slimstat_dismiss_notice') {
        return new Response(JSON.stringify({ success: true, data: { html: '<strong>6</strong><div class="slimstat-insight__pro" data-preview-key="fixture"><button data-dismiss-preview data-nonce="fixture" data-stamp="fixture">Hide Pro preview</button><p class="slimstat-insight__dismiss-error" hidden>Could not save dismissal. Try again.</p></div>' } }));
      }
      state.requests++;
      return new Promise((resolve, reject) => {
        state.complete = () => resolve(new Response(JSON.stringify({ success: true })));
        options?.signal?.addEventListener('abort', () => { state.aborted = true; reject(new DOMException('Aborted', 'AbortError')); });
      });
    };
  });
  await page.addScriptTag({ path: script });
  await expect(page.getByRole('button', { name: 'Hide Pro preview' })).toBeVisible();
});

test('keyboard dismissal recovers focus when the user has not moved @compat', async ({ page }) => {
  await page.getByRole('button', { name: 'Hide Pro preview' }).focus();
  await page.keyboard.press('Enter');
  await page.evaluate(() => (window as any).dismissal.complete());
  await expect(page.locator('.slimstat-insight__pro')).toHaveCount(0);
  await expect(page.locator('.slimstat-insight__content')).toBeFocused();
});

test('pending dismissal preserves focus and typing in another control @compat', async ({ page }) => {
  await page.getByRole('button', { name: 'Hide Pro preview' }).click();
  const editor = page.getByRole('textbox', { name: 'Editor field' });
  await editor.fill('Before');
  await page.evaluate(() => (window as any).dismissal.complete());
  await expect(page.locator('.slimstat-insight__pro')).toHaveCount(0);
  await expect(editor).toBeFocused();
  await page.keyboard.type(' after');
  await expect(editor).toHaveValue('Before after');
});

test('stalled dismissal times out and can be retried @compat', async ({ page }) => {
  const button = page.getByRole('button', { name: 'Hide Pro preview' });
  await button.click();
  await expect(button).toBeDisabled();
  await page.clock.runFor(20001);
  await expect(button).toBeEnabled();
  await expect(page.getByText('Could not save dismissal. Try again.')).toBeVisible();
  expect(await page.evaluate(() => (window as any).dismissal.aborted)).toBe(true);
  await button.click();
  await page.evaluate(() => (window as any).dismissal.complete());
  await expect(page.locator('.slimstat-insight__pro')).toHaveCount(0);
  expect(await page.evaluate(() => (window as any).dismissal.requests)).toBe(2);
});

test('unmount aborts a pending dismissal and preserves external focus @compat', async ({ page }) => {
  await page.getByRole('button', { name: 'Hide Pro preview' }).click();
  await page.getByRole('textbox').focus();
  await page.locator('.slimstat-insight').evaluate(panel => panel.dispatchEvent(new Event('slimstat:insight-unmount')));
  expect(await page.evaluate(() => (window as any).dismissal.aborted)).toBe(true);
  await expect(page.getByRole('textbox')).toBeFocused();
});
