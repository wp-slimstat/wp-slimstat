import { test, expect } from '@playwright/test';
import { runWordPressFixture } from './helpers/chart';

const fixture = (body: string) => runWordPressFixture(`<?php
if (!preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) throw new RuntimeException('Disposable DB required');
global $wpdb;
$query = static function ($sql) use ($wpdb) {
    if (false === $wpdb->query($sql)) throw new RuntimeException($wpdb->last_error);
};
${body}
`).trim();

test.describe('issue 445: browser dimension recovery', () => {
  let restoreForeignKeys: string[] = [];
  let backups: { suffix: string; ready: boolean }[] = [];
  test.beforeEach(() => {
    restoreForeignKeys = [];
    backups = [];
    const foreignKeys: { drop: string; restore: string }[] = JSON.parse(fixture(`
      $restore = [];
      $tables = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=%s", $wpdb->prefix.'slim_stats'));
      foreach ($tables as $table) {
        $ddl = $wpdb->get_row("SHOW CREATE TABLE {$table}", ARRAY_N)[1];
        foreach (explode("\\n", $ddl) as $line) {
          if (preg_match('/^CONSTRAINT (\x60[^\x60]+\x60) FOREIGN KEY /', trim($line), $match)) {
            $restore[] = ['restore' => "ALTER TABLE {$table} ADD ".rtrim(trim($line), ','),
              'drop' => "ALTER TABLE {$table} DROP FOREIGN KEY ".$match[1]];
          }
        }
      }
      echo json_encode($restore);
    `));
    for (const foreignKey of foreignKeys) {
      fixture(`$query(base64_decode('${Buffer.from(foreignKey.drop).toString('base64')}'));`);
      restoreForeignKeys.push(foreignKey.restore);
    }
    for (const suffix of ['slim_stats', 'slim_stats_archive']) {
      fixture(`$query("CREATE TABLE {$wpdb->prefix}${suffix}_issue445_backup LIKE {$wpdb->prefix}${suffix}");`);
      const backup = { suffix, ready: false };
      backups.push(backup);
      fixture(`$query("INSERT INTO {$wpdb->prefix}${suffix}_issue445_backup SELECT * FROM {$wpdb->prefix}${suffix}");`);
      backup.ready = true;
      fixture(`$query("ALTER TABLE {$wpdb->prefix}${suffix} DROP COLUMN ua_id, ENGINE=MyISAM");`);
    }
    fixture(`
      $wpdb->insert($wpdb->prefix.'slim_stats', ['dt'=>time(), 'resource'=>'/issue445-kept', 'browser'=>'Firefox', 'browser_type'=>0, 'platform'=>'Linux']);
      $wpdb->insert($wpdb->prefix.'slim_stats_archive', ['dt'=>time()-86400, 'resource'=>'/issue445-archive-kept', 'browser'=>'Safari', 'browser_type'=>0, 'platform'=>'MacOS']);
      delete_transient('slimstat_migration_offered');
      delete_transient('slimstat_migration_probe');
    `);
  });

  test.afterEach(() => {
    fixture(`
      foreach (json_decode(base64_decode('${Buffer.from(JSON.stringify(backups)).toString('base64')}'),true) as $backup) {
        $table = $wpdb->prefix . $backup['suffix'];
        if ($backup['ready']) {
          // Keep the live name present so concurrent WordPress requests cannot recreate it.
          $query("RENAME TABLE {$table} TO {$table}_issue445_discard, {$table}_issue445_backup TO {$table}");
          $query("DROP TABLE {$table}_issue445_discard");
        } else {
          $query("DROP TABLE {$table}_issue445_backup");
        }
      }
      foreach (json_decode(base64_decode('${Buffer.from(JSON.stringify(restoreForeignKeys)).toString('base64')}'),true) as $sql) $query($sql);
      wp_slimstat::clear_degradation('add_user_agent_dimension');
      delete_transient('slimstat_migration_offered');
      delete_transient('slimstat_migration_probe');
    `);
  });

  for (const recovery of ['manual SQL', 'InnoDB conversion']) {
    test(`${recovery} recovers both tables and clears the warning`, async ({ page }, info) => {
      test.setTimeout(90000);
      // The site-wide warning a failed click on 6.1.5 left behind.
      fixture(`wp_slimstat::record_degradation('add_user_agent_dimension','could not add ua_id',wp_slimstat::DEGRADATION_OPERATIONAL);`);
      await page.goto('/wp-admin/admin.php?page=slimstat_migration');
      const guidance = page.locator('#slimstat-manual-browser-repair');
      await expect(guidance).toBeVisible();
      await expect(guidance).toContainText('MyISAM');
      await expect(guidance.locator('textarea')).toHaveCount(2);
      const before = fixture(`echo json_encode($wpdb->get_results("SELECT id,resource,browser,browser_version,platform FROM {$wpdb->prefix}slim_stats ORDER BY id",ARRAY_A));`);
      const archiveBefore = fixture(`echo json_encode($wpdb->get_results("SELECT * FROM {$wpdb->prefix}slim_stats_archive ORDER BY id",ARRAY_A));`);
      // MyISAM refuses the online step on every click, so it is explained above and not offered,
      // and the old warning is gone.
      await expect(page.locator('[data-migration="add-user-agent-dimension"]')).toHaveCount(0);
      expect(fixture(`echo isset(wp_slimstat::get_degradations()['add_user_agent_dimension']) ? 'warning' : 'clear';`)).toBe('clear');
      // A page left open from before the update still has the button: its request must fail, and change nothing.
      const stale = await page.evaluate(async () => {
        const { ajaxUrl, nonce } = (window as any).SlimstatMigration;
        const body = new URLSearchParams({ action: 'slimstat_run_migrations', _ajax_nonce: nonce, migration: 'add-user-agent-dimension' });
        return (await fetch(ajaxUrl, { method: 'POST', body, credentials: 'same-origin' })).json();
      });
      expect(stale.success).toBe(false);
      expect(stale.data.message).toContain('did not complete');
      expect(fixture(`echo isset(wp_slimstat::get_degradations()['add_user_agent_dimension']) ? 'warning' : 'clear';`)).toBe('clear');
      for (const suffix of ['slim_stats', 'slim_stats_archive']) {
        expect(fixture(`echo SlimStat\\Schema\\Schema::hasColumn($wpdb,'${suffix}',$wpdb->prefix,'ua_id') ? 'present' : 'missing';`)).toBe('missing');
      }
      await page.screenshot({ path: info.outputPath('myisam-guidance.png'), fullPage: true });
      if (recovery === 'manual SQL') {
        for (const textarea of await guidance.locator('textarea').all()) {
          const sql = await textarea.inputValue();
          expect(sql).toContain('ALGORITHM=COPY');
          fixture(`$query(base64_decode('${Buffer.from(sql).toString('base64')}'));`);
        }
      } else {
        fixture(`foreach (['slim_stats','slim_stats_archive'] as $suffix) $query('ALTER TABLE '.$wpdb->prefix.$suffix.' ENGINE=InnoDB');`);
      }
      await page.reload();
      await expect(guidance).toHaveCount(0);
      if (await page.getByText('Advanced (optional)', { exact: true }).locator('..').getAttribute('open') === null) {
        await page.getByText('Advanced (optional)', { exact: true }).click();
      }
      await page.locator('[data-migration="add-user-agent-dimension"]').click();
      await expect(page.locator('#slimstat-step-add-user-agent-dimension .status')).toHaveText('Done', { timeout: 30000 });
      expect(fixture(`echo isset(wp_slimstat::get_degradations()['add_user_agent_dimension']) ? 'warning' : 'clear';`)).toBe('clear');
      expect(fixture(`echo json_encode($wpdb->get_results("SELECT id,resource,browser,browser_version,platform FROM {$wpdb->prefix}slim_stats ORDER BY id",ARRAY_A));`)).toBe(before);
      expect(fixture(`$rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}slim_stats_archive ORDER BY id",ARRAY_A); foreach($rows as &$row) unset($row['ua_id']); unset($row); echo json_encode($rows);`)).toBe(archiveBefore);
      expect(fixture(`echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}slim_stats WHERE ua_id IS NULL");`)).toBe('0');
      await page.reload();
      await expect(page.locator('#slimstat-manual-browser-repair')).toHaveCount(0);
      await expect(page.locator('[data-migration="add-user-agent-dimension"]')).toHaveCount(0);
      await page.goto('/wp-admin/index.php');
      await expect(page.locator('body')).not.toContainText('Migration: browser dimension column');
    });
  }

  test('partial recovery only offers SQL for the missing archive column', async ({ page }) => {
    fixture(`$query(SlimStat\\Schema\\Schema::addColumnSql('slim_stats','ua_id',$wpdb->prefix).', ALGORITHM=COPY');`);
    await page.goto('/wp-admin/admin.php?page=slimstat_migration');
    const guidance = page.locator('#slimstat-manual-browser-repair');
    await expect(guidance.locator('textarea')).toHaveCount(1);
    await expect(guidance.locator('textarea')).toHaveValue(/ALTER TABLE `wp_slim_stats_archive` ADD COLUMN ua_id/);
  });

  test('manual repair of empty tables clears the warning without an optional button', async ({ page }) => {
    fixture(`
      $query('DELETE FROM '.$wpdb->prefix.'slim_stats');
      foreach (['slim_stats','slim_stats_archive'] as $suffix) $query(SlimStat\\Schema\\Schema::addColumnSql($suffix,'ua_id',$wpdb->prefix).', ALGORITHM=COPY');
      wp_slimstat::record_degradation('add_user_agent_dimension','previous failure',wp_slimstat::DEGRADATION_OPERATIONAL);
    `);
    await page.goto('/wp-admin/admin.php?page=slimstat_migration');
    await expect(page.locator('#slimstat-manual-browser-repair')).toHaveCount(0);
    await expect(page.locator('[data-migration="add-user-agent-dimension"]')).toHaveCount(0);
    expect(fixture(`echo isset(wp_slimstat::get_degradations()['add_user_agent_dimension']) ? 'warning' : 'clear';`)).toBe('clear');
  });
});
