#!/usr/bin/env python3
"""Sustained load on the compact layout: tracking, report screens and the plugin's purge for --minutes.

    python3 tests/perf/storage-load.py --rows 5000000 --dataset fixture:1 --minutes 60 --timing --out <file.json>
        [--baseline <6.1.5>/src/Schema/Schema.php]   (needed in a release-candidate copy outside git)

One disposable MySQL server (ssrc-7-load, label slimstat.rc=7). The 6.1.5 tables are filled and
converted by the real engine (start -> active -> cleanup). Then, for --minutes:
  --writers tracking workers at --rate pageviews/s each: one transaction per pageview with its events,
            heatmap points and orders, the dt_out of the previous pageview, 1 % privacy erasures
  --readers report workers at --read-rate screens/s each: eight report queries over --window days
  purge     wp_slimstat_purge() (archive on) every --purge-every seconds; each run moves the cutoff
            --purge-days forward from the oldest row, like the twice-daily cron at steady state
Every --sample seconds: CPU, memory and IO of the server (cgroup), row lock waits, temporary tables
and temporary-file bytes, data directory and database size. Workers report p50/p95/p99 every 10 s.
--timing takes the machine as COORD.md section 5 says (perf.wanted -> perf.lock) for the load phase.
Results are written after every step; the verdict is PASS only when every check holds.
"""
import argparse
import contextlib
import hashlib
import json
import subprocess
import threading
import time
from pathlib import Path

import scalelib as s

parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
parser.add_argument('--rows', type=int, required=True)
parser.add_argument('--dataset', default='fixture:1', help='fixture, fixture:<seed> or realistic:<seed>')
parser.add_argument('--image', default='mysql:8.0.46')
parser.add_argument('--memory', default='1536m')
parser.add_argument('--pool', type=int, default=768, help='innodb buffer pool MiB')
parser.add_argument('--minutes', type=float, default=60)
parser.add_argument('--writers', type=int, default=4)
parser.add_argument('--rate', type=float, default=10, help='pageviews per second per writer')
parser.add_argument('--readers', type=int, default=2)
parser.add_argument('--read-rate', type=float, default=.2, help='report screens per second per reader')
parser.add_argument('--window', type=int, default=7, help='report range in days')
parser.add_argument('--purge-every', type=int, default=600)
parser.add_argument('--purge-days', type=float, default=.5)
parser.add_argument('--sample', type=int, default=15)
parser.add_argument('--timing', action='store_true', help='hold perf.lock during the load phase')
parser.add_argument('--out', required=True)
parser.add_argument('--locks', default=str(s.FREE.parents[0] / 'jaan-to/outputs/dev/production-readiness-20261221/final/locks'))
parser.add_argument('--keep', action='store_true', help='leave the server running')
parser.add_argument('--baseline', help="6.1.5's src/Schema/Schema.php (the release zip); default: git show v6.1.5 in this checkout")
args = parser.parse_args()

out = {'args': vars(args), 'started': time.strftime('%Y-%m-%d %H:%M:%S %Z'), 'checks': {}}
Path(args.out).parent.mkdir(parents=True, exist_ok=True)
logs = Path(args.out).with_suffix('.logs')
logs.mkdir(exist_ok=True)


def save():
    Path(args.out).write_text(json.dumps(out, indent=1, default=str) + '\n')


class Timing:
    """COORD.md section 5: announce, wait for every heavy job to end, then hold perf.lock."""

    def __init__(self, minutes):
        self.locks = Path(args.locks)
        self.line = f'agent 7, storage-load {args.rows} rows, {minutes:.0f} min expected, {time.strftime("%Y-%m-%d %H:%M:%S")}\n'

    def __enter__(self):
        wanted, lock = self.locks / 'perf.wanted', self.locks / 'perf.lock'
        # COORD.md section 8: a heavy step that waits on timing (heavy-*.wanted) goes first.
        while wanted.exists() or lock.exists() or list(self.locks.glob('heavy-*.wanted')):
            s.log(waiting='another timing run or a waiting heavy step')
            time.sleep(60)
        wanted.write_text(self.line)
        while list(self.locks.glob('heavy-*.lock')):
            s.log(waiting='heavy jobs', locks=[p.name for p in self.locks.glob('heavy-*.lock')])
            time.sleep(30)
        wanted.rename(lock)
        out['uptime_start'] = s.command('uptime')
        return self

    def __exit__(self, *exc):
        out['uptime_end'] = s.command('uptime')
        (self.locks / 'perf.lock').unlink(missing_ok=True)


def sample(t0, last):
    c, g = server.counters(), server.cgroup()
    io = {k: 0 for k in ('rbytes', 'wbytes', 'rios', 'wios')}
    for line in g['io'].splitlines():
        for field in line.split()[1:]:
            k, _, v = field.partition('=')
            if k in io:
                io[k] += int(v)
    datadir, db_bytes, innodb_temp, ibtmp, tmp = server.du(server.datadir, f'{server.datadir}/{db}', f'{server.datadir}/#innodb_temp',
                                                            f'{server.datadir}/ibtmp1', '/tmp')
    now = time.time()
    row = {'t': round(now - t0, 1), 'datadir': datadir, 'database': db_bytes, 'temp_files': innodb_temp + ibtmp + tmp,
           'memory': g['memory'], 'memory_peak': g['memory_peak'], **io, **c, 'cpu_usec': g['cpu_usec']}
    if last:
        dt = now - last['_at']
        row['cpu_cores'] = round((g['cpu_usec'] - last['cpu_usec']) / 1e6 / dt, 3)
        row['write_mib_s'] = round((io['wbytes'] - last['wbytes']) / dt / 2 ** 20, 3)
        row['read_mib_s'] = round((io['rbytes'] - last['rbytes']) / dt / 2 ** 20, 3)
    row['_at'] = now
    return row


def purges(t0, seconds, start, stop, found):
    """The cron: every purge-every seconds, the next purge-days slice past the oldest row."""
    k = 0
    while not stop.wait(max(0, t0 + (k + 1) * args.purge_every - time.time())):
        k += 1
        if time.time() - t0 >= seconds:
            return
        cutoff = int(start + k * args.purge_days * 86400)
        began = time.monotonic()
        code, lines, err = s.engine(server, db, 'purge', cutoff)
        found.append({'t': round(time.time() - t0, 1), 'cutoff': cutoff, 'seconds': round(time.monotonic() - began, 2), 'exit': code,
                      'result': lines[-1] if lines else None, 'stderr': err[-2000:]})
        s.log(purge=found[-1])


def pageviews():
    return int(server.sql('SELECT (SELECT COUNT(*) FROM wp_slim_stats)+(SELECT COUNT(*) FROM wp_slim_stats_archive)', db))


server = s.Server('ssrc-7-load', image=args.image, memory=args.memory,
                  mysqld=(f'--innodb-buffer-pool-size={args.pool}M',), agent=7)
s.log(starting=server.name, image=args.image)
server.remove()
server.start()
try:
    git = lambda *a: subprocess.run(['git', '-C', str(s.FREE), *a], capture_output=True, text=True).stdout.strip()
    out['versions'] = {'mysql': server.sql('SELECT VERSION()'), 'php': s.command('php', '-r', 'echo PHP_VERSION;'), 'free': str(s.FREE),
                       # A release-candidate copy is outside git: its build record names the tree.
                       'free_head': git('rev-parse', 'HEAD') or 'not a git checkout', 'free_dirty': git('status', '--short').splitlines(),
                       'schema_sha256': hashlib.sha256((s.FREE / 'src/Schema/Schema.php').read_bytes()).hexdigest()[:16],
                       'baseline': args.baseline}
    db = s.database()
    s.create(server, db, s.updated_ddl(schema=args.baseline) if args.baseline else s.updated_ddl('v6.1.5'))
    heavy = s.Heavy(args.locks, f'storage-load fill and convert, {args.rows} rows', max(10, args.rows // 40000), agent=7) if args.rows > 500000 else None
    with heavy or contextlib.nullcontext():
        s.guard_disk(server, args.rows * 1800)
        started = time.monotonic()
        s.load(server, db, args.rows, args.dataset, progress=max(10000, args.rows // 10 // 10000 * 10000))
        out['load_seconds'] = round(time.monotonic() - started, 1)
        out['conversion'] = {k: v for k, v in s.convert(server, db).items() if k != 'at_active'}
    out['at_start'] = s.measure(server, db)
    save()

    seconds = args.minutes * 60
    top, oldest, old_max = (int(v) for v in server.sql('SELECT MAX(dt),MIN(dt),MAX(id) FROM wp_slim_stats', db).split())
    before = pageviews()
    stopfile = logs / 'stop'
    stopfile.unlink(missing_ok=True)
    lock = Timing(args.minutes + 10) if args.timing else (s.Heavy(args.locks, f'storage-load {args.rows} rows', args.minutes + 5, agent=7) if args.rows > 500000 else None)
    with lock or contextlib.nullcontext():
        procs = {}
        env = {'SLIMSTAT_SCALE_STOP': str(stopfile)}
        for w in range(1, args.writers + 1):
            procs[f'write-{w}'] = s.engine(server, db, 'write', args.rate, seconds, '-', top + 1, old_max, w, popen=logs / f'write-{w}.log', env=env)
        for r in range(1, args.readers + 1):
            procs[f'read-{r}'] = s.engine(server, db, 'read', args.read_rate, seconds, top - args.window * 86400, top + 30 * 86400,
                                          popen=logs / f'read-{r}.log', env=env)
        t0, stop, purge_runs, series, last = time.time(), threading.Event(), [], [], None
        cron = threading.Thread(target=purges, args=(t0, seconds, oldest, stop, purge_runs), daemon=True)
        cron.start()
        while time.time() - t0 < seconds and all(p.poll() is None for p in procs.values()):
            last = sample(t0, last)
            series.append({k: v for k, v in last.items() if k != '_at'})
            out['samples'] = series
            save()
            time.sleep(max(0, args.sample - (time.time() - t0 - series[-1]['t'])))
        stopfile.touch()  # A worker that died early ends the run: the others stop, the checks fail.
        stop.set()
        cron.join()
        exits = {}
        for name, p in procs.items():
            try:
                exits[name] = p.wait(timeout=180)
            except subprocess.TimeoutExpired:
                p.kill()
                exits[name] = p.wait()
        out['seconds'] = round(time.time() - t0, 1)
        series.append({k: v for k, v in sample(t0, last).items() if k != '_at'})
    out['samples'], out['purges'], out['exits'] = series, purge_runs, exits

    workers, windows = {}, {}
    for name in procs:
        lines = [json.loads(line) for line in (logs / f'{name}.log').read_text().splitlines() if line.startswith('{')]
        workers[name] = next((line['summary'] for line in reversed(lines) if 'summary' in line), None)
        windows[name] = [{k: line.get(k) for k in ('t', 'ok', 'errors', 'p50', 'p95', 'p99', 'max')} for line in lines if 'ok' in line]
    out['workers'], out['windows'] = workers, windows
    writes = [w for n, w in workers.items() if n.startswith('write') and w]
    reads = [w for n, w in workers.items() if n.startswith('read') and w]
    written = sum(w['pageviews'] for w in writes)
    erased = sum(w['erased'] for w in writes)
    out['throughput'] = {'pageviews_per_s': round(written / out['seconds'], 2), 'target_pageviews_per_s': args.writers * args.rate,
                         'screens_per_s': round(sum(w['screens'] for w in reads) / out['seconds'], 3),
                         'target_screens_per_s': args.readers * args.read_rate, 'pageviews': written, 'erased': erased,
                         'events': sum(w['events'] for w in writes), 'orders': sum(w['orders'] for w in writes)}
    out['at_end'] = end = s.measure(server, db)
    first, final = series[0], series[-1]
    out['growth'] = {'database_bytes': final['database'] - first['database'], 'allocated_bytes': end['total']['allocated'] - out['at_start']['total']['allocated'],
                     'bytes_per_new_pageview': round((end['total']['allocated'] - out['at_start']['total']['allocated']) / max(1, written), 1),
                     'temp_files_max': max(r['temp_files'] for r in series),
                     'tmp_disk_tables': final['Created_tmp_disk_tables'] - first['Created_tmp_disk_tables'],
                     'row_lock_waits': final['Innodb_row_lock_waits'] - first['Innodb_row_lock_waits'],
                     'row_lock_ms': final['Innodb_row_lock_time'] - first['Innodb_row_lock_time'],
                     'memory_peak': max(r['memory_peak'] for r in series),
                     'cpu_cores_max': max((r.get('cpu_cores', 0) for r in series), default=0),
                     'io_written_bytes': final['wbytes'] - first['wbytes']}
    c = out['checks']
    c['workers_exit_0'] = all(code == 0 for code in exits.values()) and len(workers) == len(procs) and None not in workers.values()
    c['no_errors'] = all(not w.get('errors') for w in workers.values() if w) and all(not w.get('in_doubt') for w in writes)
    c['write_rate_held'] = written >= .95 * args.writers * args.rate * seconds
    c['read_rate_held'] = sum(w['screens'] for w in reads) >= .95 * args.readers * args.read_rate * seconds
    c['purges_ran'] = len(purge_runs) == int((seconds - 1) // args.purge_every) and all(p['exit'] == 0 for p in purge_runs)
    c['purges_moved_rows'] = all((p['result'] or {}).get('purged', {}).get('stats', 0) > 0 for p in purge_runs)
    c['every_pageview_accounted'] = pageviews() == before + written - erased
    c['still_compact'] = 'idx_compact_report' in end['tables']['wp_slim_stats']['indexes'] and end['artifacts'] == 0
    out['verdict'] = 'PASS' if all(c.values()) else 'FAIL'
    out['finished'] = time.strftime('%Y-%m-%d %H:%M:%S %Z')
    save()
    s.log(done=args.out, verdict=out['verdict'], checks=c, throughput=out['throughput'], growth=out['growth'])
finally:
    if not args.keep:
        server.remove()
        subprocess.run(['docker', 'network', 'rm', server.network], capture_output=True)
