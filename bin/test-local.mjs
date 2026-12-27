#!/usr/bin/env node
//
// test-local.mjs — fast local test runner mapped to your git diff.
//
//     npm run test:changed                 runs related PHPUnit, JS, and source checks;
//                                          names at-risk live-DB and Playwright specs without running them
//     npm run test:changed -- --dry        prints the plan without executing
//     npm run test:changed -- --browser    also runs the at-risk Playwright specs
//     npm run test:changed -- <file…>      plans and runs for explicit repo-relative paths

import { execSync, spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';

const root = resolve(import.meta.dirname, '..');
process.chdir(root);

const argv = process.argv.slice(2);
const command = ['changed', 'smoke'].includes(argv[0]) ? argv[0] : 'changed';
const rest = ['changed', 'smoke'].includes(argv[0]) ? argv.slice(1) : argv;

function gitLines(args) {
  const res = spawnSync('git', args, { encoding: 'utf8' });
  if (res.status !== 0) return [];
  return res.stdout.split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
}

function changedFiles() {
  const base = spawnSync('git', ['rev-parse', '--verify', 'master'], { stdio: 'ignore' }).status === 0
    ? 'master'
    : 'HEAD~1';
  const set = new Set([
    ...gitLines(['diff', '--name-only', `${base}...HEAD`]),
    ...gitLines(['diff', '--name-only', 'HEAD']),
    ...gitLines(['ls-files', '--others', '--exclude-standard']),
  ]);
  return [...set].sort();
}

function mapPhpunit(files) {
  const targets = new Set();
  for (const f of files) {
    if (!f.endsWith('.php') && f !== 'composer.json' && f !== 'phpunit.xml.dist') continue;
    if (f === 'wp-slimstat.php' || f === 'composer.json' || f === 'phpunit.xml.dist') {
      return { unit: ['tests/Unit'], integration: ['tests/Integration'] };
    }
    if (f.startsWith('tests/Unit/') && f.endsWith('Test.php') && existsSync(f)) {
      targets.add(f);
    } else if (f.startsWith('tests/Integration/') && f.endsWith('Test.php') && existsSync(f)) {
      targets.add(f);
    } else if (f.startsWith('src/Tracker/')) {
      targets.add('tests/Unit/Tracker');
    } else if (f.startsWith('src/Services/')) {
      targets.add('tests/Unit/Services');
    } else if (f.startsWith('src/Schema/')) {
      targets.add('tests/Unit/Schema');
    } else if (f.startsWith('src/Migration/')) {
      targets.add('tests/Unit/Migration');
    } else if (f.startsWith('src/Reports/') || f.startsWith('admin/view/')) {
      targets.add('tests/Unit/Reports');
      targets.add('tests/Integration');
    } else if (f.startsWith('src/Utils/')) {
      targets.add('tests/Unit/Utils');
      targets.add('tests/Unit/QueryBuilderTest.php');
      targets.add('tests/Unit/QueryIdRangePruningTest.php');
      targets.add('tests/Unit/QueryLiveObjectCacheTest.php');
    } else if (f.startsWith('src/Modules/')) {
      targets.add('tests/Unit/Components');
      targets.add('tests/Unit/Reports');
    } else if (f.startsWith('src/')) {
      targets.add('tests/Unit');
    } else if (f.startsWith('admin/')) {
      targets.add('tests/Integration');
    }
  }
  const unit = [...targets].filter((t) => t.startsWith('tests/Unit') && existsSync(t));
  const integration = [...targets].filter((t) => t.startsWith('tests/Integration') && existsSync(t));
  return { unit, integration };
}

function mapJs(files) {
  const run = new Set();
  for (const f of files) {
    if (f === 'wp-slimstat.js' || f === 'wp-slimstat.min.js') {
      run.add('tests/consent-decision.cjs');
      run.add('tests/heatmap-capture.cjs');
      run.add('tests/heatmap-sampling.cjs');
      run.add('tests/woocommerce-consent.cjs');
    } else if (f.startsWith('admin/assets/js/')) {
      run.add('tests/dashboard-widget-queue.cjs');
      run.add('tests/chart-weekly-period.cjs');
      run.add('tests/live-analytics-refresh.cjs');
      run.add('tests/video-catalog.cjs');
    } else if (f.startsWith('tests/hosting/')) {
      run.add('tests/hosting/load-test.mjs');
    } else if (f.startsWith('tests/perf/')) {
      run.add('tests/perf-tracking-fixtures.cjs');
    } else if (f.startsWith('tests/') && f.endsWith('.cjs') && existsSync(f)) {
      run.add(f);
    } else if (f.startsWith('bin/') && f.endsWith('.mjs')) {
      if (existsSync('bin/check-pr-body.test.mjs')) run.add('bin/check-pr-body.test.mjs');
    }
  }
  return [...run].sort();
}

function mapRisks(files) {
  const liveDb = new Set();
  const e2e = new Set();
  let hostingGuardRisk = false;

  for (const f of files) {
    if (f === 'wp-slimstat.php' || f.startsWith('src/Tracker/') || f === 'wp-slimstat.js') {
      hostingGuardRisk = true;
      liveDb.add('node bin/drive.mjs page / && node bin/drive.mjs hit');
      e2e.add('tracking');
    }
    if (f.startsWith('src/Services/GDPR') || f.includes('Consent') || f === 'wp-slimstat.js') {
      e2e.add('consent');
    }
    if (f.startsWith('src/Utils/Query.php') || f.startsWith('admin/view/') || f.startsWith('src/Reports/') || f.startsWith('src/Modules/Chart.php')) {
      hostingGuardRisk = true;
      liveDb.add('tests/report-summary-counts-db-test.php');
      liveDb.add('tests/acquisition-reports-db-test.php');
      liveDb.add('tests/reports-output-escaping-test.php');
      e2e.add('reports/charts');
    }
    if (f.startsWith('src/Schema/') || f.startsWith('src/Migration/') || f.includes('Purge') || f === 'uninstall.php') {
      hostingGuardRisk = true;
      liveDb.add('tests/Integration/schema-online-mysql.php');
      liveDb.add('tests/Integration/purge-selection-mysql.php');
    }
    if (f.startsWith('tests/e2e/') && f.endsWith('.spec.ts')) {
      e2e.add(f);
    }
  }
  return { liveDb: [...liveDb], e2e: [...e2e], hostingGuardRisk };
}

function runStep(label, cmd) {
  console.log(`── ${label}`);
  execSync(cmd, { stdio: 'inherit' });
}

if (command === 'smoke') {
  runStep('Playwright @compat smoke', 'npx playwright test --config=tests/e2e/playwright.config.ts --grep @compat');
  process.exit(0);
}

const dry = rest.includes('--dry');
const withBrowser = rest.includes('--browser');
const explicit = rest.filter((a) => !a.startsWith('--'));
const files = explicit.length > 0 ? explicit : changedFiles();

if (files.length === 0) {
  console.log('Nothing changed against master.');
  process.exit(0);
}

const php = mapPhpunit(files);
const js = mapJs(files);
const needsSourceChecks = files.some((f) => f.endsWith('.php') || f.endsWith('.js') || f.endsWith('.css') || f === 'composer.json' || f === '.distignore');
const risks = mapRisks(files);

console.log(`Changed files (${files.length}):`);
for (const f of files.slice(0, 20)) console.log(`  ${f}`);
if (files.length > 20) console.log(`  … and ${files.length - 20} more`);
console.log('');
console.log('Plan:');
console.log('  Source checks:', needsSourceChecks ? 'php bin/run-source-checks.php (~2.4s)' : 'none');
console.log('  JS tests:     ', js.length ? js.join(', ') : 'none');
console.log('  PHPUnit Unit: ', php.unit.length ? php.unit.join(', ') : 'none');
console.log('  PHPUnit Int:  ', php.integration.length ? php.integration.join(', ') : 'none');
console.log('  Live WP/DB:   ', risks.liveDb.length ? `${risks.liveDb.join('; ')} (run via bin/drive.mjs)` : 'none');
console.log('  Hosting risk: ', risks.hostingGuardRisk ? 'YES — CI runs Hosting compatibility (guard.py)' : 'no');
console.log('  At-risk E2E:  ', risks.e2e.length ? `${risks.e2e.join(', ')}${withBrowser ? '' : ' (not run; add --browser)'}` : 'none');

if (dry) process.exit(0);

console.log('');
if (needsSourceChecks) runStep('Source & compat checks', 'php bin/run-source-checks.php');
for (const testFile of js) runStep(`JS: ${testFile}`, `${process.execPath} ${testFile}`);
if (php.unit.length > 0) {
  runStep('PHPUnit Unit', `vendor/bin/phpunit --configuration phpunit.xml.dist ${php.unit.join(' ')}`);
}
if (php.integration.length > 0) {
  runStep('PHPUnit Integration', `vendor/bin/phpunit --configuration phpunit.xml.dist --bootstrap tests/bootstrap-integration.php ${php.integration.join(' ')}`);
}
if (withBrowser && risks.e2e.length > 0) {
  const specFiles = risks.e2e.filter((e) => e.endsWith('.spec.ts'));
  if (specFiles.length > 0) {
    runStep('Playwright E2E', `npx playwright test --config=tests/e2e/playwright.config.ts ${specFiles.join(' ')}`);
  } else {
    runStep('Playwright @compat smoke', 'npx playwright test --config=tests/e2e/playwright.config.ts --grep @compat');
  }
}

console.log('\nPASS: test:changed finished.');
