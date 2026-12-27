#!/usr/bin/env node
//
// check-pr-body.mjs — enforce that a pull request explains why, what, scope,
// blast radius, and how it was verified.
//
//     node bin/check-pr-body.mjs --pr 412
//     node bin/check-pr-body.mjs --file body.md [--draft]
//
// Draft PRs only require the five non-empty sections. Ready-for-review PRs also
// require zero unticked checkboxes in Verification and either a ticked check or
// "Nothing visible changed".

import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

export const SECTIONS = ['Why', 'What changed', 'Scope', 'Blast radius', 'Verification'];

function parseSections(body) {
  const out = {};
  let current = null;
  for (const line of body.replace(/<!--[\s\S]*?-->/g, '').split(/\r?\n/)) {
    const heading = line.match(/^##\s+(.+?)\s*$/);
    if (heading) {
      current = heading[1];
      out[current] = '';
    } else if (current !== null) {
      out[current] += `${line}\n`;
    }
  }
  return out;
}

export function checkBody(body, { draft = false } = {}) {
  const found = parseSections(String(body ?? ''));
  const problems = [];
  for (const name of SECTIONS) {
    if (!(name in found)) problems.push(`no "## ${name}" section`);
    else if (!found[name].trim()) problems.push(`"## ${name}" is empty`);
  }
  if (draft || !('Verification' in found)) return problems;

  const verification = found.Verification;
  const open = verification.split('\n').filter((l) => /^\s*[-*]\s+\[ \]/.test(l));
  if (open.length) {
    problems.push(
      `Verification has ${open.length} unticked box${open.length > 1 ? 'es' : ''}: run ${open.length > 1 ? 'them' : 'it'}, or write "Inconclusive:" and why (${open[0].trim().slice(0, 80)})`,
    );
  }
  if (!/^\s*[-*]\s+\[[xX]\]/m.test(verification) && !/nothing visible changed/i.test(verification)) {
    problems.push('Verification has no ticked check and does not say "Nothing visible changed"');
  }
  return problems;
}

function main(argv) {
  const at = (flag) => (argv.includes(flag) ? argv[argv.indexOf(flag) + 1] : undefined);
  let body;
  let draft = argv.includes('--draft');

  if (at('--pr')) {
    const out = spawnSync('gh', ['pr', 'view', at('--pr'), '--json', 'body,isDraft'], { encoding: 'utf8' });
    if (out.status !== 0) {
      console.error(`check-pr-body: gh could not read PR ${at('--pr')}: ${out.stderr.trim()}`);
      return 2;
    }
    ({ body, isDraft: draft } = JSON.parse(out.stdout));
  } else if (at('--file')) {
    body = readFileSync(at('--file'), 'utf8');
  } else {
    console.error('usage: node bin/check-pr-body.mjs --pr <number> | --file <body.md> [--draft]');
    return 2;
  }

  const problems = checkBody(body, { draft });
  if (problems.length === 0) {
    console.log(
      `PASS: PR body has ${SECTIONS.join(', ')}${draft ? ' (draft: open boxes allowed)' : ', and Verification checks are ticked'}`,
    );
    return 0;
  }
  for (const problem of problems) console.log(`::error title=PR body::${problem}`);
  console.log('\nSee .github/pull_request_template.md and .agents/skills/verify-slimstat/SKILL.md.');
  console.log('After updating the PR body, re-run the "Required checks" job.');
  return 1;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  process.exitCode = main(process.argv.slice(2));
}
