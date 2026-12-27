// Disposable pilot: BASE_URL, RUN_ID, MODE=tracking|concurrency|admin|admin-ajax|control.
import http from 'k6/http';
import encoding from 'k6/encoding';
import { check, fail, sleep } from 'k6';
import { Rate, Trend } from 'k6/metrics';
import { BASE_URL, credentials } from '../perf/lib/env.js';

if (__ENV.SLIMSTAT_HOSTING_DISPOSABLE !== '1' || !/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(BASE_URL)) {
  throw new Error('This fixture requires an explicitly armed disposable localhost stack.');
}
const mode = __ENV.MODE;
if (!['tracking', 'concurrency', 'admin', 'admin-ajax', 'control'].includes(mode) || !/^[a-zA-Z0-9_-]+$/.test(__ENV.RUN_ID || '')) {
  throw new Error('Set MODE and an alphanumeric RUN_ID.');
}
const isAdmin = mode === 'admin' || mode === 'admin-ajax';
if (isAdmin && (!/^\d{4}-\d{2}-\d{2}$/.test(__ENV.REPORT_FROM || '') || !/^\d{4}-\d{2}-\d{2}$/.test(__ENV.REPORT_TO || ''))) {
  throw new Error('Admin measurements require explicit historical report dates.');
}
const elapsed = new Trend('operation_ms', true);
const rejected = new Rate('operation_failed');
const unavailable = new Rate('http_503');
const arrival = ['tracking', 'control'].includes(mode);
const budgetMs = mode === 'admin' ? 500 : (mode === 'admin-ajax' ? 2000 : 200);
export const options = {
  noCookiesReset: true,
  scenarios: { pilot: arrival
    ? { executor: 'constant-arrival-rate', rate: 50, timeUnit: '1s', duration: '60s', preAllocatedVUs: 100, maxVUs: 100 }
    : { executor: 'constant-vus', vus: isAdmin ? 10 : 50, duration: isAdmin ? '60s' : '30s' } },
  thresholds: {
    ...(mode === 'concurrency' ? {} : { operation_ms: [`p(95)<${budgetMs}`] }),
    operation_failed: ['rate<0.001'],
    http_503: ['rate==0'],
    ...(arrival ? { dropped_iterations: ['count==0'] } : {}),
  },
};
const headers = {
  'User-Agent': 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36',
  'X-Slimstat-Bench': __ENV.RUN_ID,
};
if (__ENV.SQL_TIMING === '1') headers['X-Slimstat-Bench-Timing'] = '1';

// Core batch tabs exercised by `admin-ajax` (mirrors admin.js slimstat_load_reports).
const AJAX_TABS = [
  { page: 'slimview2', ids: ['slim_p1_01', 'slim_p1_03', 'slim_p1_04', 'slim_p1_08', 'slim_p1_10', 'slim_p1_11', 'slim_p1_12', 'slim_p1_13', 'slim_p1_18'] },
  { page: 'slimview3', ids: ['slim_p2_01', 'slim_p2_02', 'slim_p2_03', 'slim_p2_04', 'slim_p2_07', 'slim_p2_12', 'slim_p2_19', 'slim_p2_20', 'slim_p2_21'] },
  { page: 'slimview4', ids: ['slim_p4_02', 'slim_p4_05', 'slim_p4_07', 'slim_p4_09', 'slim_p4_11', 'slim_p4_12', 'slim_p4_13', 'slim_p4_18', 'slim_p4_24', 'slim_p4_25'] },
  { page: 'slimview5', ids: ['slim_p3_01', 'slim_p3_02', 'slim_p3_03', 'slim_p3_04', 'slim_p1_10', 'slim_p1_12', 'slim_p1_13'] },
];

let loggedIn = false;
// One authenticated session avoids concurrent writes to one user's session_tokens.
// Setup is outside the measured iterations; each VU imports the verified cookies.
export function setup() {
  if (!isAdmin) return {};
  const { user, pass } = credentials();
  http.get(`${BASE_URL}/wp-login.php`);
  const login = http.post(`${BASE_URL}/wp-login.php`, { log: user, pwd: pass, testcookie: '1', redirect_to: `${BASE_URL}/wp-admin/` });
  if (login.status !== 200 || login.body.includes('id="loginform"')) fail('Admin login failed');
  const cookies = http.cookieJar().cookiesForURL(`${BASE_URL}/wp-admin/`);
  if (!Object.keys(cookies).some(name => name.startsWith('wordpress_logged_in_'))) fail('Admin login failed: missing session');
  if (mode !== 'admin-ajax') return { cookies };

  // Fetch one report shell outside measurements to capture the nonce and normalized fs[] date filters.
  const shell = http.get(`${BASE_URL}/wp-admin/admin.php?page=slimview2&type=custom&from=${__ENV.REPORT_FROM}&to=${__ENV.REPORT_TO}`);
  const nonceMatch = shell.body && shell.body.match(/id=["']meta-box-order-nonce["'][^>]*value=["']([^"']+)["']/);
  if (shell.status !== 200 || !nonceMatch) fail('Admin AJAX setup failed: missing meta-box-order-nonce');
  const filters = [];
  const filterRe = /<input[^>]*class=["'][^"']*slimstat-post-filter[^"']*["'][^>]*>/g;
  for (const tag of shell.body.match(filterRe) || []) {
    const nm = tag.match(/name=["']([^"']+)["']/);
    const vm = tag.match(/value=["']([^"']*)["']/);
    if (nm && vm) filters.push([nm[1], vm[1]]);
  }
  return { cookies, nonce: nonceMatch[1], filters };
}
export default function (data) {
  let response;
  let valid;
  if (isAdmin && !loggedIn) {
    for (const [name, values] of Object.entries(data.cookies)) {
      http.cookieJar().set(BASE_URL, name, values[0]);
    }
    loggedIn = true;
  }
  if (mode === 'admin') {
    const reports = ['slimview1', 'slimview2', 'slimview3', 'slimview4', 'slimview5', 'slimview6'];
    response = http.get(`${BASE_URL}/wp-admin/admin.php?page=${reports[(__ITER + __VU - 1) % reports.length]}&type=custom&from=${__ENV.REPORT_FROM}&to=${__ENV.REPORT_TO}`, { headers });
    valid = response.status === 200 && /id=["']slimstat-(?:filters-form|gf-)/.test(response.body)
      && !/Fatal error|critical error|id="loginform"/.test(response.body);
  } else if (mode === 'admin-ajax') {
    const tab = AJAX_TABS[(__ITER + __VU - 1) % AJAX_TABS.length];
    const pairs = [
      ['action', 'slimstat_load_reports'],
      ['security', data.nonce],
      ['page', tab.page],
      ...tab.ids.map(id => ['report_ids[]', id]),
      ...(data.filters || []),
    ];
    const body = pairs.map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
    response = http.post(`${BASE_URL}/wp-admin/admin-ajax.php`, body, {
      headers: { ...headers, 'Content-Type': 'application/x-www-form-urlencoded' },
    });
    let okPayload = false;
    if (response.status === 200) {
      try {
        const json = JSON.parse(response.body);
        okPayload = Boolean(
          json
          && json.success
          && json.data
          && typeof json.data === 'object'
          && !Array.isArray(json.data)
          && tab.ids.every(id => Object.prototype.hasOwnProperty.call(json.data, id)
            && typeof json.data[id] === 'string'
            && json.data[id].trim().length > 0)
        );
      } catch (_err) {
        okPayload = false;
      }
    }
    valid = okPayload && !/Fatal error|critical error/i.test(response.body);
  } else if (mode === 'control') {
    response = http.get(`${BASE_URL}/`, { headers });
    valid = response.status === 200;
  } else {
    http.cookieJar().clear(BASE_URL);
    // Optional disposable MU fixture presents distinct synthetic visitor addresses.
    if (__ENV.BENCH_CLIENTS === 'distributed') headers['X-Slimstat-Bench-IP'] = `198.18.${__VU}.${(__ITER % 250) + 1}`;
    const resource = `${BASE_URL}/?hosting=${__ENV.RUN_ID}-${__VU}-${__ITER}`;
    response = http.post(`${BASE_URL}/wp-json/slimstat/v1/hit`, {
      action: 'slimtrack', res: encoding.b64encode(resource, 'rawurl'),
    }, { headers });
    valid = response.status === 200 && /^[1-9][0-9]*\.[a-f0-9]{64}$/.test(response.body.trim());
  }
  elapsed.add(response.timings.duration);
  rejected.add(!valid);
  unavailable.add(response.status === 503);
  check(response, { 'valid operation response': () => valid });
  if (!arrival) sleep(0.1);
}
