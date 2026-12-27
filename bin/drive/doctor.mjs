import { existsSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT } from './core.mjs';
import { evalPhpJson } from './site.mjs';

export async function doctor(site) {
  const checks = [];
  let ok = true;

  const push = (name, status, detail, fix = '') => {
    const entry = { name, status, detail };
    if (fix) entry.fix = fix;
    checks.push(entry);
    if (status === 'fail') ok = false;
  };

  // 1. Checkout bundle freshness
  const srcJs = join(ROOT, 'wp-slimstat.js');
  const minJs = join(ROOT, 'wp-slimstat.min.js');
  if (!existsSync(minJs)) {
    push('bundle', 'fail', 'wp-slimstat.min.js is missing', 'Run `npm run build`.');
  } else {
    const srcMtime = statSync(srcJs).mtimeMs;
    const minMtime = statSync(minJs).mtimeMs;
    if (minMtime + 1000 < srcMtime) {
      push('bundle', 'fail', 'wp-slimstat.min.js is older than wp-slimstat.js', 'Run `npm run build`.');
    } else {
      push('bundle', 'pass', 'wp-slimstat.min.js is up to date');
    }
  }

  // 2. HTTP home page check
  try {
    const res = await fetch(`${site.url}/`, { redirect: 'manual' });
    if (res.status === 200) {
      push('http', 'pass', `${site.url}/ returned HTTP 200`);
    } else {
      push('http', 'fail', `${site.url}/ returned HTTP ${res.status}`, `Check \`devsite logs ${site.slug || '<slug>'}\`.`);
    }
  } catch (err) {
    push('http', 'fail', `Could not reach ${site.url}/: ${err.message}`, 'Ensure the devsite container is running (`devsite list`).');
  }

  // 3. WordPress + plugin + tables via devsite wp
  if (site.slug) {
    try {
      const info = evalPhpJson(site, `
        global $wpdb, $wp_version;
        $active = class_exists('wp_slimstat');
        $statsTable = $wpdb->prefix . 'slim_stats';
        $eventsTable = $wpdb->prefix . 'slim_events';
        $hasStats = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $statsTable));
        $hasEvents = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $eventsTable));
        $statsCount = $hasStats ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$statsTable}") : 0;
        $eventsCount = $hasEvents ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$eventsTable}") : 0;
        echo wp_json_encode([
          'active' => $active,
          'version' => defined('SLIMSTAT_ANALYTICS_VERSION') ? SLIMSTAT_ANALYTICS_VERSION : null,
          'wp' => $wp_version,
          'php' => PHP_VERSION,
          'hasStats' => $hasStats,
          'hasEvents' => $hasEvents,
          'statsRows' => $statsCount,
          'eventsRows' => $eventsCount,
          'debugLog' => defined('WP_DEBUG_LOG') ? WP_DEBUG_LOG : false,
          'extObjectCache' => function_exists('wp_using_ext_object_cache') ? (bool) wp_using_ext_object_cache() : false,
        ]);
      `);

      if (info.active) {
        push('plugin', 'pass', `wp-slimstat ${info.version} active (WP ${info.wp}, PHP ${info.php}, extObjectCache=${info.extObjectCache})`);
      } else {
        push('plugin', 'fail', 'wp-slimstat is not active', `Run \`devsite wp ${site.slug} -- plugin activate wp-slimstat\`.`);
      }

      if (info.hasStats && info.hasEvents) {
        push('tables', 'pass', `slim_stats=${info.statsRows} rows, slim_events=${info.eventsRows} rows`);
      } else {
        push('tables', 'fail', `Missing SlimStat tables (stats=${info.hasStats}, events=${info.hasEvents})`, 'Activate/repair tables via plugin activation.');
      }

      // 4. Debug log check
      const logCandidates = [];
      if (typeof info.debugLog === 'string' && existsSync(info.debugLog)) logCandidates.push(info.debugLog);
      if (site.siteDir) {
        logCandidates.push(join(site.siteDir, 'wp-content/debug.log'));
        logCandidates.push(join(site.siteDir, 'html/wp-content/debug.log'));
      }
      const logPath = logCandidates.find((p) => existsSync(p));
      if (!logPath) {
        push('debugLog', 'warn', 'debug.log not found on host; PHP notices inside debug.log are not observable');
      } else {
        const tail = readFileSync(logPath, 'utf8').split(/\r?\n/).slice(-200);
        const slimLines = tail.filter((l) => /slimstat/i.test(l) && /Fatal error|Warning:|Notice:|Deprecated:|Parse error/i.test(l));
        if (slimLines.length > 0) {
          push('debugLog', 'warn', `${slimLines.length} recent SlimStat PHP diagnostic line(s) in ${logPath}`, `Inspect ${logPath}`);
        } else {
          push('debugLog', 'pass', `0 recent SlimStat PHP diagnostics in ${logPath}`);
        }
      }
    } catch (err) {
      push('wordpress', 'fail', err.message, err.fix || '');
    }
  } else {
    push('wordpress', 'warn', 'Bare URL target: skipped WP-CLI plugin/table checks');
  }

  return {
    ok,
    level: 'doctor',
    site: { slug: site.slug, url: site.url, reason: site.reason },
    checks,
  };
}
