#!/usr/bin/env node
//
// drive.mjs — single JSON-emitting CLI to verify WP SlimStat on a real WordPress.
//
//     node bin/drive.mjs --help
//     node bin/drive.mjs doctor [--site slimstat-perf]
//     node bin/drive.mjs page /
//     node bin/drive.mjs hit [--transport rest|ajax] [--keep]
//     node bin/drive.mjs option slimstat_options
//     node bin/drive.mjs state save before | restore before [--dry-run] | list
//     node bin/drive.mjs wp '<php>' | wp --file <script.php>
//     node bin/drive.mjs browser /wp-admin/admin.php?page=slimview2 --as admin --screenshot overview
//
// Every run prints one JSON object to stdout and appends a record to
// tests/e2e/out/proof/<branch>/drive.jsonl (gitignored; kept across cleanup).

import { Failure, logEvidence, parseArgs, Usage } from './drive/core.mjs';
import { browser } from './drive/browser.mjs';
import { doctor } from './drive/doctor.mjs';
import { hit } from './drive/hit.mjs';
import { page } from './drive/page.mjs';
import { resolveSite } from './drive/site.mjs';
import { option, state, wp } from './drive/state.mjs';

const COMMANDS = {
  doctor: {
    run: doctor,
    level: '—',
    valueFlags: ['site'],
    usage: 'doctor [--site <slug|url>]',
    summary: 'Health check: bundle freshness, HTTP 200, plugin active, DB tables, debug.log diagnostics.',
  },
  page: {
    run: page,
    level: 'L3',
    valueFlags: ['site', 'header', 'cookie', 'show'],
    usage: 'page <path|url> [--header "K: V"] [--cookie "..."] [--show params]',
    summary: 'Plain-HTTP visitor check: cache safety (0 Set-Cookie/no-store), tracker script, SlimStatParams, PHP notices.',
  },
  hit: {
    run: hit,
    level: 'L2',
    valueFlags: ['site', 'transport'],
    usage: 'hit [path] [--transport rest|ajax] [--keep]',
    summary: 'Fire a real tracking POST, verify id.checksum + stored wp_slim_stats row + wp_options write delta, clean up row.',
  },
  wp: {
    run: wp,
    level: 'L2',
    valueFlags: ['site', 'file'],
    usage: "wp '<php>' | wp --file <path.php>",
    summary: 'Run PHP eval or eval-file inside the target WordPress stack.',
  },
  option: {
    run: option,
    level: 'L2',
    valueFlags: ['site'],
    usage: 'option <option_name>',
    summary: 'Read a WordPress option via get_option().',
  },
  state: {
    run: state,
    level: 'L2',
    valueFlags: ['site'],
    usage: 'state save <name> | state restore <name> [--dry-run] | state list',
    summary: 'Snapshot and restore all slimstat_* options with read-back verification.',
  },
  browser: {
    run: browser,
    level: 'L4',
    valueFlags: ['site', 'as', 'width', 'height', 'wait-selector', 'wait-ms', 'click', 'click-role', 'click-name', 'screenshot', 'requests-filter'],
    usage: 'browser <path> [--as visitor|admin] [--width 1280] [--height 900] [--wait-selector CSS] [--screenshot name] [--aria]',
    summary: 'Drive a page in headless Chromium, capture console/network errors, ARIA snapshot, and screenshot.',
  },
};

function printHelp(cmdName) {
  if (cmdName && COMMANDS[cmdName]) {
    const c = COMMANDS[cmdName];
    console.log(`drive ${c.usage}\n\nLevel: ${c.level}\n${c.summary}`);
    return;
  }
  console.log('Usage: node bin/drive.mjs <command> [args] [--site <slug|http://localhost:PORT>]\n');
  for (const [name, c] of Object.entries(COMMANDS)) {
    console.log(`  ${name.padEnd(10)} (${c.level.padEnd(2)})  ${c.summary}`);
  }
  console.log('\nRun `node bin/drive.mjs <command> --help` for command flags.');
}

async function main() {
  const argv = process.argv.slice(2);
  if (argv.length === 0 || argv[0] === '--help' || argv[0] === '-h') {
    printHelp();
    return 0;
  }

  const cmdName = argv[0];
  if (argv.includes('--help') || argv.includes('-h')) {
    printHelp(cmdName);
    return 0;
  }

  const spec = COMMANDS[cmdName];
  if (!spec) {
    throw new Usage(`Unknown command "${cmdName}". Run \`node bin/drive.mjs --help\`.`);
  }

  const { flags, positional } = parseArgs(argv.slice(1), spec.valueFlags);
  const site = resolveSite(flags.site ? String(flags.site) : '');
  const result = await spec.run(site, positional, flags);
  const logFile = logEvidence({
    command: cmdName,
    args: positional,
    site: site.slug || site.url,
    ...result,
  });

  console.log(JSON.stringify({ ...result, evidenceLog: logFile }, null, 2));
  return result.ok ? 0 : 1;
}

main()
  .then((code) => { process.exitCode = code; })
  .catch((err) => {
    const exitCode = err instanceof Usage ? 2 : 1;
    const payload = {
      ok: false,
      error: err.message || String(err),
      ...(err instanceof Failure && err.fix ? { fix: err.fix } : {}),
    };
    console.log(JSON.stringify(payload, null, 2));
    process.exitCode = exitCode;
  });
