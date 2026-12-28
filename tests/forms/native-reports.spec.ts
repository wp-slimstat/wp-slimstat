/** Native controls must preserve the same authorized Form Analytics selection. */
import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
const fixture = JSON.parse(readFileSync(process.env.FORMS_QA_FIXTURE!, 'utf8'));
const password = process.env.FORMS_QA_PASSWORD_FILE ? readFileSync(process.env.FORMS_QA_PASSWORD_FILE, 'utf8').trim() : process.env.FORMS_QA_PASSWORD!;
test.beforeEach(async ({ page }) => {
  await page.goto('/wp-login.php');
  // WordPress focuses the username on a delayed timer; finish that before typing.
  await expect(page.locator('#user_login')).toBeFocused();
  await page.locator('#user_login').fill(process.env.FORMS_QA_USER || 'slimformsqa');
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await expect(page).toHaveURL(/\/wp-admin\//);
});

test('Save cannot accept a click before the filter handler is available', async ({ page }) => {
  // Keep the footer script out of the way so this also exercises a slow first load.
  await page.route('**/admin/assets/js/admin.js?*', route => route.abort());
  await page.goto('/wp-admin/admin.php?page=slimforms&fs[addon_form]=equals%20cf7%3A'+fixture.form);
  await expect(page.locator('#slimstat-save-filter')).toBeDisabled();
});

test('Native form navigation, segments, refresh, AI copy and export agree', async ({ page, context }) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  await page.goto('/wp-admin/admin.php?page=slimforms');
  await expect(page.locator('#adminmenu a[href="admin.php?page=slimforms"] .slimstat-menu-new-badge')).toBeVisible();
  await expect(page.locator('.slimstat-date-range-btn')).toBeVisible();
  await page.locator('.ss-forms-table a').filter({hasText:'Ask about a project'}).click();
  const formInput = page.locator('[name="fs[addon_form]"]');
  await expect(formInput).toHaveValue('equals cf7:'+fixture.form);
  const saved = page.waitForResponse(r=>r.url().includes('admin-ajax.php') && (r.request().postData()||'').includes('slimstat_manage_filters'));
  await page.locator('#slimstat-save-filter').click();
  expect(await (await saved).text()).toMatch(/Saved|Already saved/);
  await page.goto('/wp-admin/admin.php?page=slimforms');
  await page.locator('#slimstat-load-saved-filters').click();
  await page.locator('#slim_filters_overlay .slimstat-filter-link').filter({hasText:'cf7:'+fixture.form}).first().click();
  await expect(formInput).toHaveValue('equals cf7:'+fixture.form);
  const completed = page.locator('.ss-forms-funnel > div').filter({has:page.locator('dt',{hasText:/^Completed$/})}).locator('dd');
  await expect(completed).toBeVisible();
  const total = await completed.innerText();
  if (process.env.FORMS_QA_PRO === '1') {
    const download = page.waitForEvent('download');
    await page.locator('#slim_forms_01 .button-export-to-xls').click();
    const stream = await (await download).createReadStream();
    const chunks: Buffer[] = [];
    for await (const chunk of stream!) chunks.push(chunk);
    const csv = Buffer.concat(chunks).toString('utf8');
    expect(csv).toContain('Ask about a project');
    expect(Number(csv.trim().split(/\r?\n/)[1].split(',')[3])).toBe(Number(total.replace(/,/g,'')));
    expect(csv).not.toMatch(/PRIVATE_SENTINEL|@example/);
  }

  const refreshed = page.waitForResponse(r=>(r.request().postData()||'').includes('report_id=slim_forms_01'));
  await page.locator('#slim_forms_01 .refresh').click();
  const refresh = await refreshed;
  expect(new URLSearchParams(refresh.request().postData()!).get('fs[addon_form]')).toBe('equals cf7:'+fixture.form);
  expect(await refresh.text()).toContain('ss-forms-funnel');
  await expect(completed).toHaveText(total);
  await expect.poll(()=>page.evaluate(()=>!!(window as any).Chart?.getChart(document.querySelector('.ss-forms canvas')))).toBe(true);
  await page.getByRole('button',{name:'Copy Prompt',exact:true}).click();
  const prompt = await page.evaluate(()=>navigator.clipboard.readText());
  expect(prompt).toContain(total);
  expect(prompt).toContain('Completed');
  expect(prompt).not.toContain('Illustrative report preview');
  expect(prompt).not.toContain('Upgrade to Pro');
});

test('Filters and date range preserve form selection only on Form Analytics', async ({ page }) => {
  await page.goto('/wp-admin/admin.php?page=slimforms&fs[addon_form]=equals%20cf7%3A'+fixture.form);
  const formInput = page.locator('[name="fs[addon_form]"]');
  await page.locator('#slimstat-filter-name').selectOption('browser_type');
  await page.locator('#slimstat-filter-value').fill('2');
  await page.locator('#slimstat-filters input[type=submit]').click();
  await expect(formInput).toHaveValue('equals cf7:'+fixture.form);
  await expect(page.locator('[name="fs[browser_type]"]')).toHaveValue('equals 2');
  await expect(page.locator('.ss-forms-empty')).toBeVisible();
  if (process.env.FORMS_QA_PRO === '1') {
    await page.goto('/wp-admin/admin.php?page=slimforms&fs[addon_form]=equals%20cf7%3A'+fixture.form+'&fs[browser]=contains%20Chrome');
    await expect(page.locator('.ss-forms-funnel')).toBeVisible();
  } else {
    await page.goto('/wp-admin/admin.php?page=slimforms&fs[addon_form]=equals%20cf7%3A'+fixture.form+'&fs[country]=equals%20de');
    await expect(page.getByRole('heading',{name:'Adjust your report selection'})).toBeVisible();
    await expect(page.locator('.ss-forms-funnel')).toHaveCount(0);
  }
  await page.goto('/wp-admin/admin.php?page=slimforms&fs[addon_form]=equals%20cf7%3A'+fixture.form);
  await page.locator('.slimstat-date-range-btn').click();
  await page.getByText('Yesterday',{exact:true}).click();
  await expect(formInput).toHaveValue('equals cf7:'+fixture.form);
  await expect(page).toHaveURL(/[?&]type=yesterday(?:&|$)/);
  await expect(page.locator('.slimstat-date-range-btn')).toContainText('Yesterday');
  // A reused QA site may already have yesterday's visits; verify the selected period.
  await expect(page.locator('.ss-forms-empty, .ss-forms-funnel')).toBeVisible();
  await page.locator('#adminmenu .wp-submenu a[href="admin.php?page=slimview1"]').click();
  await expect(page).toHaveURL(/page=slimview1/);
  await expect(formInput).toHaveCount(0);
  await expect(page.locator('.slimstat-filter-list').filter({hasText:'cf7:'+fixture.form})).toHaveCount(0);
  await page.goto('/wp-admin/admin.php?page=slimview1&fs[addon_form]=equals%20cf7%3A'+fixture.form);
  await expect(formInput).toHaveCount(0);
});

test('Opening a form and going back keep the chosen date and filters', async ({ page }) => {
  const formInput = page.locator('[name="fs[addon_form]"]');
  const kept = async () => {
    await expect(page.locator('[name="fs[browser_type]"]')).toHaveValue('is_not_equal_to 2');
    await expect(page.locator('[name="fs[interval]"]')).toHaveValue('equals -7');
  };
  await page.goto('/wp-admin/admin.php?page=slimforms&type=last_7_days&fs[browser_type]=is_not_equal_to%202');
  for (const list of ['.ss-forms-ranking', '.ss-forms-table']) {
    await page.locator(list+' a').filter({hasText:'Ask about a project'}).click();
    await expect(formInput).toHaveValue('equals cf7:'+fixture.form);
    await expect(page.locator('.ss-forms-funnel')).toBeVisible();
    await kept();
    await page.getByRole('link',{name:'← All forms'}).click();
    await expect(formInput).toHaveCount(0);
    await kept();
  }
});

test('Single and batched form refresh return identical complete HTML', async ({ page }) => {
  await page.goto('/wp-admin/admin.php?page=slimforms');
  const params = await page.evaluate(() => {
    const values: Record<string, string> = {
      page: 'slimforms',
      security: (document.querySelector('#meta-box-order-nonce') as HTMLInputElement).value,
    };
    document.querySelectorAll<HTMLInputElement>('#slimstat-filters-form .slimstat-post-filter').forEach(input => { values[input.name] = input.value; });
    return values;
  });
  const single = await page.request.post('/wp-admin/admin-ajax.php', {
    form: { ...params, action: 'slimstat_load_report', report_id: 'slim_forms_01' },
  });
  const batch = await page.request.post('/wp-admin/admin-ajax.php', {
    form: { ...params, action: 'slimstat_load_reports', 'report_ids[]': 'slim_forms_01' },
  });
  expect(single.ok()).toBe(true);
  expect(batch.ok()).toBe(true);
  const html = await single.text();
  expect(html.trim()).toMatch(/^<div class="ss-forms">[\s\S]*<\/div>$/);
  expect((await batch.json()).data.slim_forms_01).toBe(html);
});

test('The report works on another screen and its links open Form Analytics', async ({ page }) => {
  // The report is pinned to its own screen, so another screen shows a copy.
  const copyTo = async (target = '') => {
    await page.goto('/wp-admin/admin.php?page=slimlayout');
    const saved = page.waitForResponse(r => (r.request().postData() ?? '').includes('action=meta-box-order'));
    await page.evaluate(id => {
      const $ = (window as any).jQuery;
      const home = $('#slimforms-sortables');
      const report = home.find('#slim_forms_01').detach();
      $('[id="slim_forms_01"]').remove();
      home.append(report);
      if (id) $('#' + id + '-sortables').append(report.clone());
      // The Customizer's own save handler, as after a real drag.
      home.sortable('option', 'stop').call(home[0]);
    }, target);
    expect((await saved).ok()).toBe(true);
  };
  try {
    for (const [target, url] of [['slimview1', '/wp-admin/admin.php?page=slimview1'], ['dashboard', '/wp-admin/index.php']]) {
      await copyTo(target);
      await page.goto(url);
      const report = page.locator('#slim_forms_01');
      await report.scrollIntoViewIfNeeded(); // Dashboard widgets load when they come into view.
      const link = report.locator('.ss-forms-table a').filter({ hasText: 'Ask about a project' });
      await expect(link).toHaveAttribute('href', new RegExp('page=slimforms&fs%5Baddon_form%5D=equals(%20|\\+)cf7%3A' + fixture.form));
      await expect(page.locator('#wp-slimstat-forms-css')).toBeAttached();
      expect(await page.evaluate(() => !!(window as any).SlimStatFormsReport)).toBe(true);
    }
    await page.locator('#slim_forms_01 .ss-forms-table a').filter({ hasText: 'Ask about a project' }).click();
    await expect(page.locator('[name="fs[addon_form]"]')).toHaveValue('equals cf7:' + fixture.form);
    await expect(page.locator('.ss-forms-funnel')).toBeVisible();
  } finally {
    await copyTo();
  }
});
