import assert from 'node:assert/strict';
import { evaluateHitResult } from './drive/hit.mjs';

const row = { id: '42', resource: '/?slimstat_drive=abc' };

// Healthy hit: only the atomic visit counter changed -> PASS
const healthy = evaluateHitResult({
  status: 200,
  insertedId: 42,
  hasSite: true,
  storedRow: row,
  optionWrites: ['slimstat_visit_id_counter'],
});
assert.equal(healthy.ok, true);
assert.deepEqual(healthy.unexpectedOptionWrites, []);

// Zero option writes at all -> PASS
const quiet = evaluateHitResult({
  status: 200,
  insertedId: 42,
  hasSite: true,
  storedRow: row,
  optionWrites: [],
});
assert.equal(quiet.ok, true);
assert.deepEqual(quiet.unexpectedOptionWrites, []);

// Regression: unexpected option write fails verification even when HTTP 200 & row stored
const regression = evaluateHitResult({
  status: 200,
  insertedId: 42,
  hasSite: true,
  storedRow: row,
  optionWrites: ['slimstat_visit_id_counter', 'slimstat_regression'],
});
assert.equal(regression.ok, false);
assert.deepEqual(regression.unexpectedOptionWrites, ['slimstat_regression']);

// Regression: transient write on tracking hot path fails verification
const transientWrite = evaluateHitResult({
  status: 200,
  insertedId: 42,
  hasSite: true,
  storedRow: row,
  optionWrites: ['_transient_slimstat_hotpath'],
});
assert.equal(transientWrite.ok, false);
assert.deepEqual(transientWrite.unexpectedOptionWrites, ['_transient_slimstat_hotpath']);

// Missing DB row or non-200 status fails verification
assert.equal(evaluateHitResult({ status: 200, insertedId: 42, hasSite: true, storedRow: null, optionWrites: [] }).ok, false);
assert.equal(evaluateHitResult({ status: 500, insertedId: null, hasSite: true, storedRow: null, optionWrites: [] }).ok, false);

console.log('PASS: drive hit fails on unexpected option/transient writes while allowing slimstat_visit_id_counter');
