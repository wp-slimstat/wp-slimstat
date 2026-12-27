#!/usr/bin/env node
//
// run-js-tests.mjs — run all standalone Node behavioral tests in parallel.
//
//     npm run test:js
//     node bin/run-js-tests.mjs [--filter=substr]

import { spawn } from 'node:child_process';
import { existsSync, readdirSync } from 'node:fs';
import { join, resolve } from 'node:path';

const root = resolve(import.meta.dirname, '..');
const filterArg = process.argv.slice(2).find((a) => a.startsWith('--filter='));
const filter = filterArg ? filterArg.slice('--filter='.length) : '';

function discover() {
  // heatmap-capture.cjs launches Playwright Chromium and runs in browser lanes (`npm run test:heatmap-capture`).
  const browserOnly = new Set(['heatmap-capture.cjs']);
  const files = [];
  for (const name of readdirSync(join(root, 'tests')).sort()) {
    if (name.endsWith('.cjs') && !browserOnly.has(name)) files.push(join('tests', name));
  }
  if (existsSync(join(root, 'tests/hosting/load-test.mjs'))) {
    files.push('tests/hosting/load-test.mjs');
  }
  if (existsSync(join(root, 'bin'))) {
    for (const name of readdirSync(join(root, 'bin')).sort()) {
      if (name.endsWith('.test.mjs')) files.push(join('bin', name));
    }
  }
  return filter ? files.filter((f) => f.includes(filter)) : files;
}

const files = discover();
if (files.length === 0) {
  console.error(`FAIL: 0 JS tests matched${filter ? ` filter '${filter}'` : ''}`);
  process.exit(1);
}

const started = Date.now();
const results = await Promise.all(
  files.map(
    (file) =>
      new Promise((done) => {
        const child = spawn(process.execPath, [join(root, file)], { cwd: root });
        let out = '';
        let err = '';
        child.stdout.on('data', (c) => { out += c; });
        child.stderr.on('data', (c) => { err += c; });
        child.on('close', (code) => done({ file, code: code ?? 1, out: out.trim(), err: err.trim() }));
      }),
  ),
);

const failed = results.filter((r) => r.code !== 0);
const elapsed = ((Date.now() - started) / 1000).toFixed(2);

if (failed.length > 0) {
  console.error(`\nFAIL: ${failed.length}/${files.length} JS test(s) failed (${elapsed}s):`);
  for (const f of failed) {
    console.error(`\n── ${f.file}\n${[f.out, f.err].filter(Boolean).join('\n')}`);
  }
  process.exit(1);
}

console.log(`PASS: ${results.length}/${files.length} JS tests passed in ${elapsed}s`);
