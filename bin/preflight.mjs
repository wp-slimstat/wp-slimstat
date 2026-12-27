#!/usr/bin/env node
//
// preflight.mjs — fail-fast local verification matching PR CI in fastest-first order.
//
//     npm run preflight
//     npm run preflight -- --skip-pot
//
// Runs the same programs CI calls, stopping on the first failure.

import { execSync, spawnSync } from 'node:child_process';
import { resolve } from 'node:path';

const root = resolve(import.meta.dirname, '..');
const args = new Set(process.argv.slice(2));
const skipPot = args.has('--skip-pot');

function hasCommand(cmd) {
  return spawnSync('sh', ['-c', `command -v ${cmd} >/dev/null 2>&1`]).status === 0;
}

const steps = [
  ['Source & compat checks (parallel PHP)', 'php bin/run-source-checks.php'],
  ['JS behavioral tests (parallel Node)', 'node bin/run-js-tests.mjs'],
  ['Hosting & deploy harness unit tests', 'python3 tests/hosting/guard-test.py && python3 tests/free-deploy-evidence-test.py'],
  ['PHPUnit Unit', 'composer test:unit'],
  ['PHPUnit Integration', 'composer test:integration'],
  ['Assertion floor', 'composer test:assertion-floor'],
  ['PHPStan', 'composer phpstan'],
  ['Production autoloader & scoped parity', 'bash bin/verify-autoloader.sh'],
  ['POT catalog freshness', !skipPot && hasCommand('wp') ? 'composer i18n:check' : null],
];

const started = Date.now();
for (const [label, command] of steps) {
  process.stdout.write(`── ${label}\n`);
  if (command === null) {
    console.log(`   skipped (${skipPot ? '--skip-pot' : 'wp CLI not found on PATH'})`);
    continue;
  }
  try {
    execSync(command, { cwd: root, stdio: 'inherit' });
  } catch {
    console.error(`\nFAIL: preflight stopped at: ${label}`);
    process.exit(1);
  }
}

const elapsed = ((Date.now() - started) / 1000).toFixed(1);
console.log(`\nPASS: preflight passed in ${elapsed}s.`);
console.log('Next: run your test plan against a real WordPress with `node bin/drive.mjs` and record results in the PR Verification section.');
