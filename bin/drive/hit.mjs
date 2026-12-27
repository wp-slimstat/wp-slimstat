import { randomBytes } from 'node:crypto';
import { Failure } from './core.mjs';
import { evalPhpJson } from './site.mjs';

function b64url(str) {
  return Buffer.from(str, 'utf8').toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function snapshotOptions(site) {
  return evalPhpJson(site, `
    global $wpdb;
    $rows = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'slimstat%' OR option_name LIKE '_transient_slimstat%' OR option_name LIKE '_transient_timeout_slimstat%' ORDER BY option_name", ARRAY_A);
    $map = [];
    foreach ($rows as $r) {
      $map[$r['option_name']] = md5((string) $r['option_value']) . '|' . (string) $r['autoload'];
    }
    echo wp_json_encode($map);
  `);
}

export function evaluateHitResult({ status, insertedId, hasSite, storedRow, optionWrites = [] }) {
  const unexpectedOptionWrites = optionWrites.filter((k) => k !== 'slimstat_visit_id_counter');
  const ok = status === 200
    && Boolean(insertedId)
    && (!hasSite || (Boolean(storedRow) && unexpectedOptionWrites.length === 0));
  return { ok, unexpectedOptionWrites };
}

export async function hit(site, positional, flags) {
  const transport = String(flags.transport || 'rest').toLowerCase();
  if (!['rest', 'ajax'].includes(transport)) {
    throw new Failure(`Unsupported transport "${transport}"`, { fix: 'Use --transport rest or --transport ajax.' });
  }

  const runToken = randomBytes(4).toString('hex');
  const rawPath = positional[0] || `/?slimstat_drive=${runToken}`;
  const resourceUrl = /^https?:\/\//i.test(rawPath)
    ? rawPath
    : `${site.url}${rawPath.startsWith('/') ? '' : '/'}${rawPath}`;

  const beforeOpts = site.slug ? snapshotOptions(site) : null;

  const endpoint = transport === 'rest'
    ? `${site.url}/wp-json/slimstat/v1/hit`
    : `${site.url}/wp-admin/admin-ajax.php`;

  const body = new URLSearchParams({
    action: 'slimtrack',
    res: b64url(resourceUrl),
  });

  const started = Date.now();
  const res = await fetch(endpoint, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36',
    },
    body: body.toString(),
  });
  const elapsedMs = Date.now() - started;
  const text = (await res.text()).trim();
  const match = text.match(/^([1-9][0-9]*)\.([a-f0-9]{64})$/);
  const insertedId = match ? Number(match[1]) : null;

  let storedRow = null;
  let optionWrites = [];
  let cleanedUp = false;

  if (site.slug) {
    const afterOpts = snapshotOptions(site);
    const allKeys = new Set([...Object.keys(beforeOpts || {}), ...Object.keys(afterOpts || {})]);
    for (const k of allKeys) {
      if ((beforeOpts || {})[k] !== (afterOpts || {})[k]) {
        optionWrites.push(k);
      }
    }

    if (insertedId) {
      storedRow = evalPhpJson(site, `
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, resource, dt, visit_id, content_type, browser, platform FROM {$wpdb->prefix}slim_stats WHERE id = %d", ${insertedId}), ARRAY_A);
        echo wp_json_encode($row);
      `);

      if (!flags.keep) {
        evalPhpJson(site, `
          global $wpdb;
          $deleted = $wpdb->delete($wpdb->prefix . 'slim_stats', ['id' => ${insertedId}], ['%d']);
          echo wp_json_encode(['deleted' => (int) $deleted]);
        `);
        cleanedUp = true;
      }
    }
  }

  const { ok, unexpectedOptionWrites } = evaluateHitResult({
    status: res.status,
    insertedId,
    hasSite: Boolean(site.slug),
    storedRow,
    optionWrites,
  });

  return {
    ok,
    level: 'L2',
    transport,
    endpoint,
    resource: resourceUrl,
    status: res.status,
    elapsedMs,
    response: text.slice(0, 120),
    insertedId,
    storedRow,
    optionWrites,
    unexpectedOptionWrites,
    cleanedUp,
  };
}
