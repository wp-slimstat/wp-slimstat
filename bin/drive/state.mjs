import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join, relative, resolve } from 'node:path';
import { Failure, ROOT, Usage } from './core.mjs';
import { evalPhpJson, runWp } from './site.mjs';

function stateDir(site) {
  const dir = join(homedir(), '.cache', 'slimstat-drive', site.slug || 'default', 'state');
  mkdirSync(dir, { recursive: true });
  return dir;
}

export async function wp(site, positional, flags) {
  if (flags.file) {
    const abs = resolve(ROOT, String(flags.file));
    if (!existsSync(abs)) {
      throw new Failure(`PHP file not found: ${flags.file}`, { fix: 'Pass a valid repo-relative path to --file.' });
    }
    const rel = relative(ROOT, abs);
    const containerPath = !rel.startsWith('..')
      ? `/var/www/html/wp-content/plugins/wp-slimstat/${rel}`
      : abs;
    const out = runWp(site, ['eval-file', containerPath, ...positional]);
    return { ok: true, level: 'L2', file: rel, stdout: out.trim() };
  }

  const code = positional[0];
  if (!code) throw new Usage("Usage: drive wp '<php>' | drive wp --file <script.php>");
  const out = runWp(site, ['eval', code]).trim();
  try {
    return { ok: true, level: 'L2', value: JSON.parse(out) };
  } catch {
    return { ok: true, level: 'L2', stdout: out };
  }
}

export async function option(site, positional) {
  const name = positional[0];
  if (!name) throw new Usage('Usage: drive option <option_name>');
  if (!/^[a-zA-Z0-9_.-]+$/.test(name)) throw new Usage(`Invalid option name: ${name}`);
  const res = evalPhpJson(site, `
    $sentinel = '__SLIMSTAT_ABSENT__';
    $val = get_option('${name}', $sentinel);
    echo wp_json_encode(['exists' => $val !== $sentinel, 'value' => $val === $sentinel ? null : $val]);
  `);
  return { ok: true, level: 'L2', name, ...res };
}

function readSlimstatOptionRows(site) {
  return evalPhpJson(site, `
    global $wpdb;
    $rows = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'slimstat%' ORDER BY option_name", ARRAY_A);
    echo wp_json_encode($rows);
  `);
}

export async function state(site, positional, flags) {
  const action = positional[0];
  const name = positional[1];
  const dir = stateDir(site);

  if (action === 'list') {
    const names = readdirSync(dir).filter((f) => f.endsWith('.json')).map((f) => f.slice(0, -5)).sort();
    return { ok: true, level: 'L2', states: names };
  }

  if (!['save', 'restore'].includes(action) || !name || !/^[a-zA-Z0-9._-]+$/.test(name)) {
    throw new Usage('Usage: drive state save <name> | restore <name> [--dry-run] | list');
  }

  const file = join(dir, `${name}.json`);

  if (action === 'save') {
    const rows = readSlimstatOptionRows(site);
    writeFileSync(file, JSON.stringify({ savedAt: new Date().toISOString(), site: site.slug, rows }, null, 2), 'utf8');
    return { ok: true, level: 'L2', action: 'save', name, count: rows.length, file };
  }

  if (!existsSync(file)) {
    throw new Failure(`Saved state "${name}" does not exist`, { fix: `Run \`node bin/drive.mjs state list\` to see saved states.` });
  }

  const snapshot = JSON.parse(readFileSync(file, 'utf8'));
  const targetRows = snapshot.rows || [];
  const currentRows = readSlimstatOptionRows(site);
  const currentByName = new Map(currentRows.map((r) => [r.option_name, r]));
  const targetByName = new Map(targetRows.map((r) => [r.option_name, r]));

  const toDelete = [...currentByName.keys()].filter((k) => !targetByName.has(k));
  const toUpsert = targetRows.filter((r) => {
    const cur = currentByName.get(r.option_name);
    return !cur || cur.option_value !== r.option_value || cur.autoload !== r.autoload;
  });

  if (flags['dry-run']) {
    return {
      ok: true,
      level: 'L2',
      action: 'restore',
      dryRun: true,
      name,
      wouldDelete: toDelete,
      wouldUpsert: toUpsert.map((r) => r.option_name),
    };
  }

  const b64Payload = Buffer.from(JSON.stringify({ toDelete, toUpsert }), 'utf8').toString('base64');
  evalPhpJson(site, `
    global $wpdb;
    $plan = json_decode(base64_decode('${b64Payload}'), true);
    foreach ($plan['toDelete'] as $name) {
      $wpdb->delete($wpdb->options, ['option_name' => $name], ['%s']);
    }
    foreach ($plan['toUpsert'] as $row) {
      $wpdb->replace($wpdb->options, [
        'option_name' => $row['option_name'],
        'option_value' => $row['option_value'],
        'autoload' => $row['autoload'],
      ], ['%s', '%s', '%s']);
    }
    if (function_exists('wp_cache_flush')) { wp_cache_flush(); }
    echo wp_json_encode(['applied' => true]);
  `);

  const afterRows = readSlimstatOptionRows(site);
  const verified = JSON.stringify(afterRows) === JSON.stringify(targetRows);
  if (!verified) {
    throw new Failure(`State restore "${name}" failed read-back verification`, {
      fix: 'Check for concurrent option writes on the target site and retry restore.',
    });
  }

  return {
    ok: true,
    level: 'L2',
    action: 'restore',
    name,
    deleted: toDelete.length,
    upserted: toUpsert.length,
    verified: true,
  };
}
