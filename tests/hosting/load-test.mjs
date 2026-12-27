import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source = fs.readFileSync(new URL('./load.js', import.meta.url), 'utf8')
  .replace(/^import .*;$/gm, '').replace('export default function', 'function iterate').replace(/export /g, '');
let posts = 0, jarSets = 0, reports = 0;
const jar = { cookiesForURL: () => ({wordpress_logged_in_test: ['session']}), set: () => jarSets++, clear: () => {} };
const response = {status: 200, body: '<form id="slimstat-filters-form">', timings: {duration: 1}};
const context = vm.createContext({
  __ENV: {SLIMSTAT_HOSTING_DISPOSABLE:'1', RUN_ID:'test', MODE:'admin', REPORT_FROM:'2026-08-01', REPORT_TO:'2026-08-31'},
  BASE_URL:'http://127.0.0.1:18827', __ITER:0, __VU:1,
  credentials: () => ({user:'admin',pass:'test'}),
  http: {get: url => { if(url.includes('admin.php')) reports++; return response; }, post: () => {posts++;return response;}, cookieJar: () => jar},
  Rate: class {add(){}}, Trend: class {add(){}}, check: () => {}, sleep: () => {}, fail: msg => {throw Error(msg);}
});
vm.runInContext(source, context);
assert.equal(typeof context.setup, 'function', 'Authenticate before measured iterations');
const data = context.setup();
context.iterate(data);context.iterate(data);
assert.equal(posts, 1);assert.equal(jarSets, 1);assert.equal(reports, 2);
context.http.post = () => ({status:200,body:'<form id="loginform">'});
assert.throws(() => context.setup(), /login failed/i);
console.log('PASS: authenticate once outside measurements, import session, reject failed authentication');

const visited = [];
context.http.get = url => { visited.push(url); return response; };
for (let vu = 1; vu <= 6; vu++) { context.__VU = vu; context.iterate(data); }
assert.equal(new Set(visited.map(url => new URL(url).searchParams.get('page'))).size, 6,
  'The first six VUs must cover every report even when later iterations are slow');
for (const mode of ['tracking', 'admin', 'admin-ajax', 'concurrency']) {
  const isolated = vm.createContext({...context, __ENV: {...context.__ENV, MODE: mode}});
  const config = vm.runInContext(source + '; options;', isolated);
  assert.equal(config.thresholds.http_503[0], 'rate==0');
  assert.equal(config.thresholds.operation_failed[0], 'rate<0.001');
  if (mode === 'concurrency') assert.equal(config.thresholds.operation_ms, undefined,
    'The documented concurrency budget is zero503; the200ms budget belongs to50RPS tracking');
  else assert.equal(config.thresholds.operation_ms[0], mode === 'admin' ? 'p(95)<500' : (mode === 'admin-ajax' ? 'p(95)<2000' : 'p(95)<200'));
}
console.log('PASS: complete initial report mix and original scenario-specific budgets');

// Verify admin-ajax extracts nonce + fs[] filters in setup(), fires real slimstat_load_reports POSTs,
// and requires every requested report ID to return a non-empty string payload.
const ajaxPosts = [];
const ajaxFailedFlags = [];
const ajaxCheckResults = [];
let ajaxResponseOverride = null;
const ajaxCtx = vm.createContext({
  __ENV: {SLIMSTAT_HOSTING_DISPOSABLE:'1', RUN_ID:'test', MODE:'admin-ajax', REPORT_FROM:'2026-08-01', REPORT_TO:'2026-08-31'},
  BASE_URL:'http://127.0.0.1:18827', __ITER:0, __VU:1,
  credentials: () => ({user:'admin',pass:'test'}),
  http: {
    get: url => url.includes('admin.php')
      ? {status:200, body:'<input type="hidden" id="meta-box-order-nonce" value="nonce123"/><input type="hidden" name="fs[interval]" class="slimstat-post-filter" value="equals -30"/>', timings:{duration:1}}
      : response,
    post: (url, body) => {
      if (url.includes('admin-ajax.php')) {
        ajaxPosts.push(body);
        const requestedIds = new URLSearchParams(body).getAll('report_ids[]');
        const payload = ajaxResponseOverride
          ? ajaxResponseOverride(requestedIds)
          : {success:true, data:Object.fromEntries(requestedIds.map(id => [id, `<div>${id}</div>`]))};
        return {status:200, body:JSON.stringify(payload), timings:{duration:5}};
      }
      return response;
    },
    cookieJar: () => jar
  },
  Rate: class {
    constructor(name) { this.name = name; }
    add(val) { if (this.name === 'operation_failed') ajaxFailedFlags.push(Boolean(val)); }
  },
  Trend: class {add(){}},
  check: (_res, checks) => { ajaxCheckResults.push(Boolean(checks['valid operation response']())); },
  sleep: () => {}, fail: msg => {throw Error(msg);}
});
vm.runInContext(source, ajaxCtx);
const ajaxData = ajaxCtx.setup();
assert.equal(ajaxData.nonce, 'nonce123');
assert.equal(JSON.stringify(ajaxData.filters), JSON.stringify([['fs[interval]', 'equals -30']]));
for (let vu = 1; vu <= 4; vu++) { ajaxCtx.__VU = vu; ajaxCtx.iterate(ajaxData); }
assert.equal(ajaxPosts.length, 4);
assert.ok(ajaxPosts[0].includes('action=slimstat_load_reports'));
assert.ok(ajaxPosts[0].includes('security=nonce123'));
assert.ok(ajaxPosts[0].includes('report_ids%5B%5D=slim_p1_01'));
assert.ok(ajaxPosts[0].includes('fs%5Binterval%5D=equals%20-30'));
assert.deepEqual(ajaxFailedFlags, [false, false, false, false], 'Complete payloads for all requested report IDs must pass');
assert.deepEqual(ajaxCheckResults, [true, true, true, true]);

// Partial / omitted report (e.g. a callback threw inside load_reports()), empty string, non-string, or empty array must fail.
const invalidPayloads = [
  ids => ({success:true, data:Object.fromEntries(ids.slice(0, -1).map(id => [id, `<div>${id}</div>`]))}),
  ids => ({success:true, data:{...Object.fromEntries(ids.map(id => [id, `<div>${id}</div>`])), [ids[0]]: '   '}}),
  ids => ({success:true, data:{...Object.fromEntries(ids.map(id => [id, `<div>${id}</div>`])), [ids[0]]: null}}),
  () => ({success:true, data:[]}),
];
for (const makeInvalid of invalidPayloads) {
  ajaxFailedFlags.length = 0;
  ajaxCheckResults.length = 0;
  ajaxResponseOverride = makeInvalid;
  ajaxCtx.__VU = 1;
  ajaxCtx.iterate(ajaxData);
  assert.deepEqual(ajaxFailedFlags, [true], 'Partial or malformed AJAX report payload must be recorded as failed');
  assert.deepEqual(ajaxCheckResults, [false], 'Partial or malformed AJAX report payload must fail check()');
}
console.log('PASS: admin-ajax extracts nonce/filters, exercises tabs, and rejects partial/malformed report payloads');
