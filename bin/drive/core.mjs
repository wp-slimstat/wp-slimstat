import { execFileSync, spawnSync } from 'node:child_process';
import { appendFileSync, mkdirSync, realpathSync } from 'node:fs';
import { join, resolve } from 'node:path';

export const ROOT = realpathSync(resolve(import.meta.dirname, '../..'));

export class Usage extends Error {
  constructor(message) {
    super(message);
    this.exitCode = 2;
  }
}

export class Failure extends Error {
  constructor(message, { fix = '', data = {} } = {}) {
    super(message);
    this.fix = fix;
    this.data = data;
    this.exitCode = 1;
  }
}

export function branchSlug() {
  const res = spawnSync('git', ['rev-parse', '--abbrev-ref', 'HEAD'], { cwd: ROOT, encoding: 'utf8' });
  const raw = res.status === 0 ? res.stdout.trim() : 'detached';
  return raw.replace(/[^a-zA-Z0-9._-]+/g, '_').slice(0, 64) || 'detached';
}

export function proofDir() {
  const dir = join(ROOT, 'tests/e2e/out/proof', branchSlug());
  mkdirSync(dir, { recursive: true });
  return dir;
}

export function logEvidence(entry) {
  const dir = proofDir();
  const record = { ts: new Date().toISOString(), ...entry };
  appendFileSync(join(dir, 'drive.jsonl'), `${JSON.stringify(record)}\n`, 'utf8');
  return join(dir, 'drive.jsonl');
}

export function parseArgs(argv, valueFlags = []) {
  const valSet = new Set(valueFlags);
  const flags = {};
  const positional = [];
  for (let i = 0; i < argv.length; i++) {
    const token = argv[i];
    if (token === '--') {
      positional.push(...argv.slice(i + 1));
      break;
    }
    if (!token.startsWith('--')) {
      positional.push(token);
      continue;
    }
    const eq = token.indexOf('=');
    const key = eq >= 0 ? token.slice(2, eq) : token.slice(2);
    if (eq >= 0) {
      const val = token.slice(eq + 1);
      if (key in flags) flags[key] = Array.isArray(flags[key]) ? [...flags[key], val] : [flags[key], val];
      else flags[key] = val;
    } else if (valSet.has(key)) {
      if (i + 1 >= argv.length) throw new Usage(`Missing value for --${key}`);
      const val = argv[++i];
      if (key in flags) flags[key] = Array.isArray(flags[key]) ? [...flags[key], val] : [flags[key], val];
      else flags[key] = val;
    } else {
      flags[key] = true;
    }
  }
  return { flags, positional };
}

export function runCmd(bin, args, opts = {}) {
  return execFileSync(bin, args, { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, ...opts });
}
