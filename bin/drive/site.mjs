import { spawnSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync, realpathSync } from 'node:fs';
import { join } from 'node:path';
import { Failure, ROOT } from './core.mjs';

function parseEnvFile(path) {
  const out = {};
  if (!existsSync(path)) return out;
  for (const raw of readFileSync(path, 'utf8').split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || line.startsWith('#')) continue;
    const eq = line.indexOf('=');
    if (eq < 1) continue;
    const k = line.slice(0, eq).trim();
    let v = line.slice(eq + 1).trim();
    if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
      v = v.slice(1, -1);
    }
    out[k] = v;
  }
  return out;
}

function listDevsites() {
  const base = '/srv/dev/sites';
  if (!existsSync(base)) return [];
  const sites = [];
  for (const slug of readdirSync(base).sort()) {
    const envPath = join(base, slug, 'site.env');
    if (!existsSync(envPath)) continue;
    const env = parseEnvFile(envPath);
    let pluginReal = '';
    if (env.PLUGIN_SRC && existsSync(env.PLUGIN_SRC)) {
      try { pluginReal = realpathSync(env.PLUGIN_SRC); } catch { pluginReal = env.PLUGIN_SRC; }
    }
    sites.push({ slug, env, envPath, siteDir: join(base, slug), pluginReal });
  }
  return sites;
}

function devsiteLoopbackUrl(slug) {
  const res = spawnSync('devsite', ['url', slug, '--loopback'], { encoding: 'utf8' });
  if (res.status !== 0) return null;
  const url = res.stdout.trim();
  return /^https?:\/\//.test(url) ? url.replace(/\/$/, '') : null;
}

export function resolveSite(requested) {
  const target = requested || process.env.SLIMSTAT_DRIVE_SITE || '';

  if (/^https?:\/\//i.test(target)) {
    if (!/^https?:\/\/(127\.0\.0\.1|localhost)(:\d+)?(\/|$)/i.test(target)) {
      throw new Failure(`Refusing non-local URL "${target}"`, {
        fix: 'Pass a local devsite slug (--site slimstat-perf) or localhost URL.',
      });
    }
    return {
      slug: null,
      url: target.replace(/\/$/, ''),
      adminUser: process.env.WP_ADMIN_USER || 'admin',
      adminPass: process.env.WP_ADMIN_PASS || 'password',
      siteDir: null,
      reason: 'explicit URL',
    };
  }

  const sites = listDevsites();
  let chosen = null;
  let reason = '';

  if (target) {
    if (target.toLowerCase().includes('cookiehold')) {
      throw new Failure(`Refusing unrelated site "${target}"`, {
        fix: 'Use a wp-slimstat devsite such as --site slimstat or --site slimstat-perf.',
      });
    }
    chosen = sites.find((s) => s.slug === target) ?? null;
    reason = 'explicit --site slug';
    if (!chosen) {
      throw new Failure(`Devsite "${target}" not found under /srv/dev/sites/`, {
        fix: 'Run `devsite list` to see available sites, or create one with `devsite new <slug> --plugin .`.',
      });
    }
  } else {
    const matching = sites.filter((s) => s.pluginReal === ROOT);
    // Prefer a disposable site bound to this checkout (e.g. slimstat-perf) before standing `slimstat`.
    chosen = matching.find((s) => s.slug !== 'slimstat') ?? matching[0] ?? null;
    reason = chosen ? `devsite bound to ${ROOT}` : '';
  }

  if (!chosen) {
    throw new Failure(`No devsite found pointing at ${ROOT}`, {
      fix: 'Pass --site <slug|http://localhost:PORT> or create a site with `devsite new <slug> --plugin .`.',
    });
  }

  const url = devsiteLoopbackUrl(chosen.slug)
    || (chosen.env.LOOPBACK_URL ? chosen.env.LOOPBACK_URL.replace(/\/$/, '') : null)
    || (chosen.env.LOOPBACK_PORT ? `http://localhost:${chosen.env.LOOPBACK_PORT}` : null)
    || (chosen.env.PORT ? `http://localhost:${chosen.env.PORT}` : null);
  if (!url) {
    throw new Failure(`Could not determine loopback URL for devsite "${chosen.slug}"`, {
      fix: `Run \`devsite url ${chosen.slug} --loopback\` to check the site status.`,
    });
  }

  return {
    slug: chosen.slug,
    url,
    adminUser: chosen.env.WP_USER || chosen.env.WP_ADMIN_USER || chosen.env.ADMIN_USER || 'admin',
    adminPass: chosen.env.WP_PASS || chosen.env.WP_ADMIN_PASS || chosen.env.ADMIN_PASS || 'password',
    siteDir: chosen.siteDir,
    reason,
  };
}

export function runWp(site, wpArgs) {
  if (!site.slug) {
    throw new Failure('WP-CLI execution requires a devsite slug (not a bare URL)', {
      fix: 'Pass --site <devsite-slug> (for example --site slimstat-perf).',
    });
  }
  const res = spawnSync('devsite', ['wp', site.slug, '--', ...wpArgs], {
    encoding: 'utf8',
    maxBuffer: 16 * 1024 * 1024,
  });
  if (res.status !== 0) {
    throw new Failure(`devsite wp ${site.slug} failed (exit ${res.status}): ${(res.stderr || res.stdout).trim().slice(0, 400)}`, {
      fix: `Run \`devsite wp ${site.slug} -- ${wpArgs.slice(0, 3).join(' ')}\` to inspect.`,
      data: { stdout: res.stdout, stderr: res.stderr, exitCode: res.status },
    });
  }
  return res.stdout;
}

export function evalPhpJson(site, phpCode) {
  const out = runWp(site, ['eval', phpCode]).trim();
  const lines = out.split(/\r?\n/).filter(Boolean);
  for (let i = lines.length - 1; i >= 0; i--) {
    try {
      return JSON.parse(lines[i]);
    } catch {
      // Keep scanning backwards in case a plugin emitted a line before JSON.
    }
  }
  try {
    return JSON.parse(out);
  } catch {
    throw new Failure(`Expected JSON from wp eval, got: ${out.slice(0, 300)}`, {
      fix: 'Check PHP output or debug.log on the target site.',
    });
  }
}
