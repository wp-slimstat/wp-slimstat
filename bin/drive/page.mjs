import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { proofDir } from './core.mjs';

function toArray(v) {
  if (!v) return [];
  return Array.isArray(v) ? v : [v];
}

export async function page(site, positional, flags) {
  const rawPath = positional[0] || '/';
  const targetUrl = /^https?:\/\//i.test(rawPath)
    ? rawPath
    : `${site.url}${rawPath.startsWith('/') ? '' : '/'}${rawPath}`;

  const headers = {
    'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36',
  };
  for (const h of toArray(flags.header)) {
    const idx = h.indexOf(':');
    if (idx > 0) headers[h.slice(0, idx).trim()] = h.slice(idx + 1).trim();
  }
  if (flags.cookie) headers.Cookie = String(flags.cookie);

  const res = await fetch(targetUrl, { headers, redirect: 'manual' });
  const html = await res.text();

  const setCookie = typeof res.headers.getSetCookie === 'function'
    ? res.headers.getSetCookie()
    : (res.headers.get('set-cookie') ? [res.headers.get('set-cookie')] : []);
  const cacheControl = res.headers.get('cache-control') || '';
  const pragma = res.headers.get('pragma') || '';

  const trackerMatch = html.match(/wp-slimstat(?:\.min)?\.js(?:\?[^"'\s>]*)?/i);
  const paramsMatch = html.match(/(?:var\s+)?SlimStatParams\s*=\s*(\{[\s\S]*?\})\s*;/);
  let slimstatParams = null;
  if (paramsMatch) {
    try {
      slimstatParams = JSON.parse(paramsMatch[1]);
    } catch {
      slimstatParams = { parseError: true, raw: paramsMatch[1].slice(0, 200) };
    }
  }

  const noticeMatches = html.match(/(?:Fatal error|Parse error|Warning|Notice|Deprecated):\s+[^\n<]{1,200}/gi) || [];
  const cacheSafe = setCookie.length === 0
    && !/\bno-store\b/i.test(cacheControl)
    && !/\bno-cache\b/i.test(pragma);

  const pagesDir = join(proofDir(), 'pages');
  mkdirSync(pagesDir, { recursive: true });
  const safeName = (rawPath.replace(/[^a-zA-Z0-9._-]+/g, '_').replace(/^_+|_+$/g, '') || 'home').slice(0, 64);
  const artifact = join(pagesDir, `${safeName}.html`);
  writeFileSync(artifact, html, 'utf8');

  const ok = res.status === 200 && noticeMatches.length === 0;

  return {
    ok,
    level: 'L3',
    url: targetUrl,
    status: res.status,
    cacheSafe,
    setCookie,
    cacheControl,
    pragma,
    trackerScript: trackerMatch ? trackerMatch[0] : null,
    slimstatParams: flags.show === 'params'
      ? slimstatParams
      : (slimstatParams && !slimstatParams.parseError
        ? {
            ajaxurl: slimstatParams.ajaxurl || null,
            baseurl: slimstatParams.baseurl || null,
            transport: slimstatParams.transport || null,
            gdpr_enabled: slimstatParams.gdpr_enabled ?? null,
            anonymous_tracking: slimstatParams.anonymous_tracking ?? null,
            set_tracker_cookie: slimstatParams.set_tracker_cookie ?? null,
            keys: Object.keys(slimstatParams),
          }
        : slimstatParams),
    phpNotices: noticeMatches,
    artifact,
  };
}
