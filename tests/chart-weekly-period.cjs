// Run the shipped chart callbacks: dashboard assets have no global end date,
// and separate charts must clip their last week to their own reporting period.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../admin/assets/js/slimstat-chart.js', 'utf8');
const warnings = [];
const context = {
    document: {
        addEventListener: (_event, callback) => callback(),
        querySelectorAll: () => [],
        documentElement: { dir: '' },
        body: { classList: { contains: () => false } },
    },
    window: { innerWidth: 1440 },
    sessionStorage: { length: 0 },
    jQuery: () => ({ hasClass: () => true }),
    slimstat_chart_vars: { start_of_week: 1, end_date_string: null },
    Chart: function (_ctx, config) { return config; },
    console: { warn: (...args) => warnings.push(args), debug: () => {} },
};
// Expose closures only in this test; the production script keeps its private API.
const end = source.lastIndexOf('});');
assert(end > 0);
vm.runInNewContext(source.slice(0, end) + 'this.createChart = createChart; this.getLabel = slimstatGetLabel;' + source.slice(end), context);
const translations = { now: 'Now', today: 'Today' };
function tick(periodEnd) {
    const labels = ['2026/11/02', '2026/11/09'];
    const chart = context.createChart({ canvas: { clientWidth: 800 } }, labels, [], [], [], {}, 'weekly', null, translations, 10, 'test', 'line', periodEnd);
    return chart.options.scales.x.ticks.callback.call({ getLabelForValue: i => labels[i] }, 1, 1, []);
}
const endOfPeriod = Date.UTC(2026, 10, 11, 23, 59, 59) / 1000;
assert.equal(tick(endOfPeriod), 'Nov 9 - Nov 11', 'dashboard tick clips to its own period without a global date');
context.slimstat_chart_vars.end_date_string = '2026/12/31 23:59:59';
assert.equal(tick(endOfPeriod), 'Nov 9 - Nov 11', 'another chart cannot extend this period');
assert.equal(tick(Date.UTC(2026, 10, 15, 23, 59, 59) / 1000), 'Nov 9 - Nov 15', 'full week ends before the next week');
context.slimstat_chart_vars.end_date_string = null;
assert.equal(context.getLabel('2026/11/09', false, 'weekly', translations), 'Nov 9 - Nov 15', 'legacy response with neither end date still formats a week');
assert.equal(warnings.length, 0, 'no caught label errors');
console.log('PASS: dashboard and independent weekly chart periods, full weeks and missing-date fallback');
