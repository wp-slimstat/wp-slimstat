import { test, expect } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const script = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../admin/assets/js/promotions.js');

test.beforeEach(async ({ page }) => {
  await page.clock.install();
  await page.setContent('<div id="wpbody-content"><div class="wrap"><h1>Dashboard</h1><label>Another field<input></label><div id="slimstat-notice-latest-news" data-ajax-url="/ajax" data-notice-key="release-6-1-5" data-notice-stamp="stamp" data-notice-nonce="nonce"><button class="slimstat-release-dismiss">Dismiss announcement</button><p role="status"></p></div></div></div>');
  await page.evaluate(() => {
    (window as any).SlimStatPromotions = { dismissError:'Could not save dismissal. Try again.' };
    const state = (window as any).dismissal = { requests:0, aborted:false, complete:(_success = true) => {} };
    window.fetch = async (_, options) => {
      state.requests++;
      return new Promise((resolve,reject) => {
        state.complete = (success = true) => resolve(new Response(JSON.stringify({success})));
        options?.signal?.addEventListener('abort',()=>{ state.aborted=true; reject(new DOMException('Aborted','AbortError')); });
      });
    };
  });
  await page.addScriptTag({path:script});
});
test('banner dismissal preserves focus and typing elsewhere @compat', async ({page}) => {
  await page.getByRole('button').click();
  await page.getByRole('textbox').fill('Before');
  await page.evaluate(()=>(window as any).dismissal.complete());
  await expect(page.locator('#slimstat-notice-latest-news')).toHaveCount(0);
  await expect(page.getByRole('textbox')).toBeFocused();
  await page.keyboard.type(' after'); await expect(page.getByRole('textbox')).toHaveValue('Before after');
});
test('failed banner dismissal stays visible and can be retried @compat', async ({page}) => {
  await page.getByRole('button').click();
  await page.evaluate(()=>(window as any).dismissal.complete(false));
  await expect(page.getByRole('status')).toHaveText('Could not save dismissal. Try again.');
  await expect(page.getByRole('button')).toBeEnabled();
  await page.getByRole('button').focus(); await page.keyboard.press('Enter');
  await page.evaluate(()=>(window as any).dismissal.complete());
  await expect(page.getByRole('heading')).toBeFocused();
  expect(await page.evaluate(()=>(window as any).dismissal.requests)).toBe(2);
});
test('stalled banner dismissal has a deadline and duplicate clicks do not send extra writes @compat', async ({page}) => {
  await page.getByRole('button').click();
  await page.getByRole('button').dispatchEvent('click');
  expect(await page.evaluate(()=>(window as any).dismissal.requests)).toBe(1);
  await page.clock.runFor(20001);
  await expect(page.getByRole('button')).toBeEnabled();
  await expect(page.getByRole('status')).toContainText('Try again.');
  expect(await page.evaluate(()=>(window as any).dismissal.aborted)).toBe(true);
});
