import assert from 'node:assert/strict';
import { checkBody, SECTIONS } from './check-pr-body.mjs';

const valid = `
## Why
Speed up report queries on large installs.

## What changed
- Added lossless primary-key range pruning in Query.php.

## Scope
Covers single-table slim_stats date-range queries; excludes schema changes.

## Blast radius
Two-way door; runs on admin report queries only, 0 writes.

## Verification
- [x] L1 npm run preflight -> all green
- [x] L2 node bin/drive.mjs hit -> HTTP 200, +0 wp_options writes
`;

assert.deepEqual(checkBody(valid), [], 'valid ready PR body must pass');
assert.deepEqual(checkBody(valid.replace('- [x] L1', '- [ ] L1'), { draft: true }), [], 'draft allows open boxes');
assert.ok(checkBody(valid.replace('- [x] L1', '- [ ] L1')).some((m) => m.includes('unticked box')), 'ready PR rejects unticked box');

const nothingVisible = valid.replace(/- \[x\].*\n/g, '') + 'Nothing visible changed. Ran npm run preflight.\n';
assert.deepEqual(checkBody(nothingVisible), [], '"Nothing visible changed" passes without boxes');

const noEvidence = valid.replace(/- \[x\].*\n/g, '') + 'Looks good to me.\n';
assert.ok(checkBody(noEvidence).some((m) => m.includes('no ticked check')), 'plain prose without checks or Nothing visible changed fails');

for (const section of SECTIONS) {
  const missing = valid.replace(`## ${section}`, '## Other');
  assert.ok(checkBody(missing).some((m) => m.includes(section)), `missing "${section}" must fail`);
}

const commentOnly = valid.replace('Speed up report queries on large installs.', '<!-- placeholder -->');
assert.ok(checkBody(commentOnly).some((m) => m.includes('"## Why" is empty')), 'HTML-comment-only section counts as empty');

console.log('PASS: check-pr-body validates sections, draft mode, unticked boxes, and evidence');
